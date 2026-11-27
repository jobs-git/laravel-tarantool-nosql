<?php

use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Support\Carbon;
use Tarantool\Nosql\Eloquent\Model;
use Tarantool\Nosql\Models\FailedJob;
use Tarantool\Nosql\Models\Job;
use Tarantool\Nosql\Queue\DatabaseQueue;
use Tarantool\Nosql\Schema\Blueprint;
use Tarantool\Nosql\Schema\Schema;

class TestIncompleteJob extends Model
{
    protected $table = 'incomplete_jobs';
    protected $primaryKey = 'id';
    public $incrementing = false;
    public $timestamps = false;

    public array $schema = ['id', 'queue'];
}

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
        $table->timestamp('reserved_at')->nullable();
        $table->timestamp('available_at');
        $table->timestamp('created_at');
    });

    Schema::create('failed_jobs', function (Blueprint $table) {
        $table->id();
        $table->string('uuid')->unique();
        $table->string('connection');
        $table->string('queue')->index();
        $table->string('payload');
        $table->string('exception');
        $table->timestamp('failed_at');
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
        'available_at' => Carbon::now(),
        'created_at' => Carbon::now(),
    ]);

    expect($id)->toBe(1);

    $id2 = Job::query()->insertGetId([
        'queue' => 'default',
        'payload' => 'second-payload',
        'attempts' => 0,
        'reserved_at' => null,
        'available_at' => Carbon::now(),
        'created_at' => Carbon::now(),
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
            'available_at' => Carbon::now(),
            'created_at' => Carbon::now(),
        ],
        [
            'id' => 11,
            'queue' => 'default',
            'payload' => 'second',
            'attempts' => 0,
            'reserved_at' => null,
            'available_at' => Carbon::now(),
            'created_at' => Carbon::now(),
        ],
    ]);

    $first = Job::where(['id' => 10])->first();
    $second = Job::where(['id' => 11])->first();

    expect($first['payload'])->toBe('first')
        ->and($second['payload'])->toBe('second');
});

test('it can push and pop a job through DatabaseQueue', function () {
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
    $now = Carbon::now();

    $returned = FailedJob::query()->insertGetId([
        'uuid' => $uuid,
        'connection' => 'tarantool',
        'queue' => 'default',
        'payload' => 'failed-payload',
        'exception' => 'test exception',
        'failed_at' => $now,
    ]);

    expect($returned)->toBe($uuid);

    $found = FailedJob::where(['uuid' => $uuid])->first();

    expect($found)->not->toBeNull()
        ->and($found['id'])->toBe(1)
        ->and($found['uuid'])->toBe($uuid)
        ->and($found['payload'])->toBe('failed-payload')
        ->and($found['failed_at'])->toBeInstanceOf(\DateTimeInterface::class)
        ->and($found['failed_at']->format('Y-m-d H:i:s'))->toBe($now->format('Y-m-d H:i:s'));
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

    $manager->extend('database', fn () => new \Tarantool\Nosql\Queue\DatabaseConnector($resolver));

    $queue = $manager->connection('database');

    expect($queue)->toBeInstanceOf(\Tarantool\Nosql\Queue\DatabaseQueue::class);

    $queue->pushRaw('via-manager', 'default');

    $job = $queue->pop('default');

    expect($job)->not->toBeNull()
        ->and($job->getRawBody())->toBe('via-manager');
});

test('it pops a delayed job after its available_at passes', function () {
    $queue = makeJobQueue();

    $queue->later(3600, 'App\\Jobs\\Later', ['x' => 1], 'default');
    expect($queue->pop('default'))->toBeNull();

    // No Lua hack - move it via the Builder
    Job::where(['id' => 1])->update(['available_at' => Carbon::now()->subHour()]);

    $job = $queue->pop('default');
    expect($job)->not->toBeNull()
        ->and($job->getRawBody())->toContain('Later');
});

test('it pops a reserved job again after retry_after expires', function () {
    $queue = makeJobQueue();

    $queue->pushRaw('reserve-me', 'default');
    $first = $queue->pop('default');
    expect($first)->not->toBeNull();
    expect($queue->pop('default'))->toBeNull();

    // No Lua hack - move it via the Builder
    Job::where(['id' => 1])->update(['reserved_at' => Carbon::now()->subHour()]);

    $again = $queue->pop('default');
    expect($again)->not->toBeNull()
        ->and($again->getRawBody())->toBe('reserve-me');
});

test('it records a failed job in failed_jobs', function () {
    $queue = makeJobQueue();

    $queue->pushRaw('will-fail', 'default');
    $job = $queue->pop('default');
    expect($job)->not->toBeNull();

    $failer = new \Tarantool\Nosql\Queue\DatabaseFailedJobProvider(
        new \Tarantool\Nosql\Support\ModelResolver,
        'failed_jobs'
    );

    $failer->log('tarantool', 'default', 'will-fail', new \RuntimeException('boom'));

    $failed = FailedJob::where(['queue' => 'default'])->first();
    expect($failed)->not->toBeNull()
        ->and($failed['payload'])->toBe('will-fail')
        ->and($failed['exception'])->toContain('boom');
});