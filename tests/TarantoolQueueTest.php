<?php

use Illuminate\Database\Capsule\Manager as Capsule;
use Tarantool\Nosql\Eloquent\Model;
use Tarantool\Nosql\Models\FailedJob;
use Tarantool\Nosql\Models\Job;
use Tarantool\Nosql\Queue\DatabaseQueue;
use Tarantool\Nosql\Schema\Blueprint;
use Tarantool\Nosql\Schema\Schema;

// A Model whose $schema is missing the columns the queue protocol needs.
// Keep this one - it tests the user-model-is-incomplete error path.
// It has no shipped fallback, so it must still throw 'missing required column(s)'.
class TestIncompleteJob extends Model
{
    protected $table = 'incomplete_jobs';
    protected $primaryKey = 'id';
    public $incrementing = false;
    public $timestamps = false;

    public array $schema = ['id', 'queue'];
}

// Built the way the queue manager builds it: the manager calls setContainer()
// in a real app. Without it, later() fails on $this->container->bound('events').
// No model argument: the queue discovers the shipped Job by fallback for 'jobs'.
function makeJobQueue(): DatabaseQueue
{
    $queue = new DatabaseQueue(Capsule::connection(), 'jobs', 'default', 90);
    $queue->setContainer(\Illuminate\Container\Container::getInstance());

    return $queue;
}

beforeEach(function () {
    Capsule::connection()->evaluate("
        local space = box.space['app_jobs']
        if space ~= nil then space:drop() end
        local failed = box.space['app_failed_jobs']
        if failed ~= nil then failed:drop() end
    ");

    Schema::create('jobs', function (Blueprint $table) {
        $table->id('id');
        $table->string('queue');
        $table->string('payload');
        $table->integer('attempts');
        $table->integer('reserved_at')->nullable();
        $table->integer('available_at');
        $table->integer('created_at');
    });

    Schema::create('failed_jobs', function (Blueprint $table) {
        $table->string('uuid')->index();
        $table->string('connection');
        $table->string('queue');
        $table->string('payload');
        $table->string('exception');
        $table->string('failed_at');
    });
});

afterEach(function () {
    Capsule::connection()->evaluate("
        local space = box.space['app_jobs']
        if space ~= nil then space:drop() end
        local failed = box.space['app_failed_jobs']
        if failed ~= nil then failed:drop() end
    ");
});

test('it can insertGetId and return the id', function () {
    $id = Job::query()->insertGetId([
        'queue' => 'default',
        'payload' => 'test-payload',
        'attempts' => 0,
        'reserved_at' => null,
        'available_at' => time(),
        'created_at' => time(),
    ]);

    expect($id)->toBe(1);

    $id2 = Job::query()->insertGetId([
        'queue' => 'default',
        'payload' => 'second-payload',
        'attempts' => 0,
        'reserved_at' => null,
        'available_at' => time(),
        'created_at' => time(),
    ]);

    expect($id2)->toBe(2);
});

test('it can bulk insert jobs', function () {
    Job::query()->insert([
        [
            'id' => 10,
            'queue' => 'default',
            'payload' => 'first',
            'attempts' => 0,
            'reserved_at' => null,
            'available_at' => time(),
            'created_at' => time(),
        ],
        [
            'id' => 11,
            'queue' => 'default',
            'payload' => 'second',
            'attempts' => 0,
            'reserved_at' => null,
            'available_at' => time(),
            'created_at' => time(),
        ],
    ]);

    $first = Job::where(['id' => 10])->first();
    $second = Job::where(['id' => 11])->first();

    expect($first['payload'])->toBe('first')
        ->and($second['payload'])->toBe('second');
});

test('it can push and pop a job through DatabaseQueue', function () {
    // No model argument: the queue discovers shipped Job by fallback for 'jobs'.
    $queue = makeJobQueue();

    $queue->pushRaw('hello-queue', 'default');

    $stored = Job::where(['id' => 1])->first();
    expect($stored)->not->toBeNull()
        ->and($stored['payload'])->toBe('hello-queue');

    $job = $queue->pop('default');

    expect($job)->not->toBeNull()
        ->and($job->getRawBody())->toBe('hello-queue');

    $job->delete();

    expect($queue->pop('default'))->toBeNull();
});

test('it returns null when popping an empty queue', function () {
    $queue = makeJobQueue();

    expect($queue->pop('default'))->toBeNull();
});

test('it does not pop a job that is not available yet', function () {
    $queue = makeJobQueue();

    $queue->later(3600, 'App\\Jobs\\Later', ['x' => 1], 'default');

    expect($queue->pop('default'))->toBeNull();
});

test('it does not pop a reserved job until the reservation expires', function () {
    $queue = makeJobQueue();

    $queue->pushRaw('reserve-me', 'default');

    $first = $queue->pop('default');
    expect($first)->not->toBeNull();

    // Reserved and not expired: nothing else to pop.
    expect($queue->pop('default'))->toBeNull();
});

test('it increments attempts on pop', function () {
    $queue = makeJobQueue();

    $queue->pushRaw('attempts', 'default');

    $job = $queue->pop('default');

    expect($job->attempts())->toBe(1);
});

test('it releases a job back onto the queue keeping its attempts', function () {
    $queue = makeJobQueue();

    $queue->pushRaw('release-me', 'default');

    $job = $queue->pop('default');
    expect($job->attempts())->toBe(1);

    $job->release(0);

    $again = $queue->pop('default');

    expect($again)->not->toBeNull()
        ->and($again->getRawBody())->toBe('release-me')
        ->and($again->attempts())->toBe(2);
});

test('it reports size and can clear a queue', function () {
    $queue = makeJobQueue();

    $queue->pushRaw('one', 'default');
    $queue->pushRaw('two', 'default');
    $queue->pushRaw('other', 'emails');

    expect($queue->size('default'))->toBe(2)
        ->and($queue->size('emails'))->toBe(1);

    $queue->clear('default');

    expect($queue->size('default'))->toBe(0)
        ->and($queue->size('emails'))->toBe(1);
});

test('it throws a clear error when no Model exists for the queue table', function () {
    $queue = new DatabaseQueue(Capsule::connection(), 'orphan_jobs', 'default', 90);

    expect(fn () => $queue->pop('default'))
        ->toThrow(RuntimeException::class, "No Tarantool Model found for the 'orphan_jobs' table");
});

test('it throws a clear error when the Model schema lacks required queue columns', function () {
    $queue = new DatabaseQueue(Capsule::connection(), 'incomplete_jobs', 'default', 90);

    expect(fn () => $queue->pop('default'))
        ->toThrow(RuntimeException::class, 'missing required column(s)');
});

test('it accepts an explicit model instead of discovery', function () {
    $queue = new DatabaseQueue(Capsule::connection(), 'whatever_name', 'default', 90, false, Job::class);

    expect($queue->pop('default'))->toBeNull();
});

test('it can insertGetId a failed job with uuid', function () {
    $uuid = '019d1234-5678-4abc-9def-0123456789ab';

    $returned = FailedJob::query()->insertGetId([
        'uuid' => $uuid,
        'connection' => 'tarantool',
        'queue' => 'default',
        'payload' => 'failed-payload',
        'exception' => 'test exception',
        'failed_at' => date('Y-m-d H:i:s'),
    ]);

    expect($returned)->toBe($uuid);

    $found = FailedJob::where(['uuid' => $uuid])->first();

    expect($found)->not->toBeNull()
        ->and($found['payload'])->toBe('failed-payload');
});

test('it resolves through QueueManager', function () {
    $container = \Illuminate\Container\Container::getInstance();

    $resolver = new class implements \Illuminate\Database\ConnectionResolverInterface {
        public function connection($name = null)
        {
            return Capsule::connection($name);
        }

        public function getDefaultConnection()
        {
            return 'default';
        }

        public function setDefaultConnection($name)
        {
        }
    };

    $container->instance('db', $resolver);

    // Fake config - Capsule tests have no illuminate/config, and
    // QueueManager + ModelResolver both call config() / app('config')
    $config = new class([
        'database' => [
            'default' => 'default',
            'connections' => [
                'tarantool' => ['database' => 'app'],
            ],
        ],
        'tarantool' => ['database' => 'app'],
        'queue' => [
            'default' => 'database',
            'connections' => [
                'database' => [
                    'driver' => 'database',
                    'table' => 'jobs',
                    'queue' => 'default',
                    'retry_after' => 90,
                    'connection' => null,
                ],
            ],
        ],
    ]) implements \ArrayAccess {
        public function __construct(protected array $items)
        {
        }

        public function get($key, $default = null)
        {
            $value = $this->items;
            foreach (explode('.', $key) as $segment) {
                if (! is_array($value) || ! array_key_exists($segment, $value)) {
                    return $default;
                }
                $value = $value[$segment];
            }
            return $value;
        }

        public function offsetExists($offset): bool
        {
            return $this->get($offset) !== null;
        }

        public function offsetGet($offset): mixed
        {
            return $this->get($offset);
        }

        public function offsetSet($offset, $value): void
        {
            $this->items[$offset] = $value;
        }

        public function offsetUnset($offset): void
        {
            unset($this->items[$offset]);
        }
    };

    $container->instance('config', $config);

    $manager = new \Illuminate\Queue\QueueManager($container);

    // This is what ServiceProvider now does - 0 args, returns a Connector
    $manager->extend('database', fn () => new \Tarantool\Nosql\Queue\DatabaseConnector($resolver));

    // No addConnection() - QueueManager has no such method.
    // It reads the connection config from app('config') above.
    $queue = $manager->connection('database');

    expect($queue)->toBeInstanceOf(\Tarantool\Nosql\Queue\DatabaseQueue::class);

    $queue->pushRaw('via-manager', 'default');

    $job = $queue->pop('default');

    expect($job)->not->toBeNull()
        ->and($job->getRawBody())->toBe('via-manager');
});