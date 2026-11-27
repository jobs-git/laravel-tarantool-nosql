<?php

use Carbon\Carbon;
use DateTimeImmutable;
use Illuminate\Database\Capsule\Manager as Capsule;
use Tarantool\Nosql\Eloquent\Model;
use Tarantool\Nosql\Schema\Blueprint;
use Tarantool\Nosql\Schema\Schema;

class TimestampTestUserFull extends Model
{
    protected $table = 'users';
    protected $primaryKey = 'id';
    public $incrementing = false;
    public $timestamps = false;

    public array $schema = ['id', 'name', 'email', 'created_at', 'updated_at', 'deleted_at'];
}

class TimestampTestUserNoTimestamps extends Model
{
    protected $table = 'users';
    protected $primaryKey = 'id';
    public $incrementing = false;
    public $timestamps = false;

    public array $schema = ['id', 'name', 'email'];
}

class TimestampTestUserCreatedOnly extends Model
{
    protected $table = 'users';
    protected $primaryKey = 'id';
    public $incrementing = false;
    public $timestamps = false;

    public array $schema = ['id', 'name', 'email', 'created_at'];
}

class TimestampTestUserUpdatedOnly extends Model
{
    protected $table = 'users';
    protected $primaryKey = 'id';
    public $incrementing = false;
    public $timestamps = false;

    public array $schema = ['id', 'name', 'email', 'updated_at'];
}

beforeEach(function () {
    Capsule::connection()->evaluate("
        local space = box.space['app_users']
        if space ~= nil then space:drop() end
    ");

    Schema::create('users', function (Blueprint $table) {
        $table->id('id');
        $table->string('name');
        $table->string('email')->nullable();
        $table->timestamp('created_at')->nullable();
        $table->timestamp('updated_at')->nullable();
        $table->timestamp('deleted_at')->nullable();
    });
});

test('it sets created_at and updated_at on create when both are in schema', function () {
    $before = Carbon::now()->subSeconds(5);

    TimestampTestUserFull::create([
        'id' => 1,
        'name' => '【entity-Sarah Connor¦canonical_name=Sarah Connor】',
        'email' => 'sarah@resistance.org',
    ]);

    $after = Carbon::now()->addSeconds(5);

    $user = TimestampTestUserFull::where(['id' => 1])->first();

    expect($user['created_at'])->toBeInstanceOf(DateTimeImmutable::class);
    expect($user['updated_at'])->toBeInstanceOf(DateTimeImmutable::class);
    expect($user['deleted_at'])->toBeNull();
    expect($user['created_at']->format('Y-m-d H:i:s'))->toBe($user['updated_at']->format('Y-m-d H:i:s'));
    expect($user['created_at']->getTimestamp())->toBeGreaterThanOrEqual($before->getTimestamp());
    expect($user['created_at']->getTimestamp())->toBeLessThanOrEqual($after->getTimestamp());
    expect($user['updated_at']->getTimestamp())->toBeGreaterThanOrEqual($before->getTimestamp());
    expect($user['updated_at']->getTimestamp())->toBeLessThanOrEqual($after->getTimestamp());
});

test('it respects explicit created_at and updated_at on create', function () {
    $explicitCreated = new DateTimeImmutable('2026-06-06 12:00:00');
    $explicitUpdated = new DateTimeImmutable('2026-06-07 12:00:00');

    TimestampTestUserFull::create([
        'id' => 2,
        'name' => 'Terminator',
        'email' => 't800@skynet.org',
        'created_at' => $explicitCreated,
        'updated_at' => $explicitUpdated,
    ]);

    $user = TimestampTestUserFull::where(['id' => 2])->first();

    expect($user['created_at'])->toBeInstanceOf(DateTimeImmutable::class);
    expect($user['created_at']->format('Y-m-d H:i:s'))->toBe('2026-06-06 12:00:00');
    expect($user['updated_at']->format('Y-m-d H:i:s'))->toBe('2026-06-07 12:00:00');
    expect($user['deleted_at'])->toBeNull();
});

test('it sets only created_at when only created_at is in schema', function () {
    Capsule::connection()->evaluate("
        local space = box.space['app_users']
        if space ~= nil then space:drop() end
    ");

    Schema::create('users', function (Blueprint $table) {
        $table->id('id');
        $table->string('name');
        $table->string('email')->nullable();
        $table->timestamp('created_at')->nullable();
    });

    TimestampTestUserCreatedOnly::create([
        'id' => 3,
        'name' => 'Created Only',
        'email' => 'created@test.org',
    ]);

    $user = TimestampTestUserCreatedOnly::where(['id' => 3])->first();

    expect($user['created_at'])->toBeInstanceOf(DateTimeImmutable::class);
    expect(abs($user['created_at']->getTimestamp() - time()))->toBeLessThan(10);
});

test('it sets only updated_at when only updated_at is in schema', function () {
    Capsule::connection()->evaluate("
        local space = box.space['app_users']
        if space ~= nil then space:drop() end
    ");

    Schema::create('users', function (Blueprint $table) {
        $table->id('id');
        $table->string('name');
        $table->string('email')->nullable();
        $table->timestamp('updated_at')->nullable();
    });

    TimestampTestUserUpdatedOnly::create([
        'id' => 4,
        'name' => 'Updated Only',
        'email' => 'updated@test.org',
    ]);

    $user = TimestampTestUserUpdatedOnly::where(['id' => 4])->first();

    expect($user['updated_at'])->toBeInstanceOf(DateTimeImmutable::class);
    expect(abs($user['updated_at']->getTimestamp() - time()))->toBeLessThan(10);
});

test('it does not set timestamps when no timestamp columns are in schema', function () {
    Capsule::connection()->evaluate("
        local space = box.space['app_users']
        if space ~= nil then space:drop() end
    ");

    Schema::create('users', function (Blueprint $table) {
        $table->id('id');
        $table->string('name');
        $table->string('email')->nullable();
    });

    TimestampTestUserNoTimestamps::create([
        'id' => 5,
        'name' => 'No Timestamps',
        'email' => 'none@test.org',
    ]);

    $user = TimestampTestUserNoTimestamps::where(['id' => 5])->first();

    expect($user['name'])->toBe('No Timestamps');
    expect($user['email'])->toBe('none@test.org');
});

test('it updates updated_at on update and preserves created_at', function () {
    $oldCreated = new DateTimeImmutable('2026-01-01 10:00:00');
    $oldUpdated = new DateTimeImmutable('2026-01-01 10:00:00');

    TimestampTestUserFull::create([
        'id' => 10,
        'name' => 'John Connor',
        'email' => 'john@resistance.org',
        'created_at' => $oldCreated,
        'updated_at' => $oldUpdated,
    ]);

    TimestampTestUserFull::where(['id' => 10])->update([
        'name' => 'John T. Connor',
    ]);

    $updated = TimestampTestUserFull::where(['id' => 10])->first();

    expect($updated['name'])->toBe('John T. Connor');
    expect($updated['created_at']->format('Y-m-d H:i:s'))->toBe('2026-01-01 10:00:00');
    expect($updated['updated_at'])->toBeInstanceOf(DateTimeImmutable::class);
    expect($updated['updated_at']->format('Y-m-d H:i:s'))->not->toBe('2026-01-01 10:00:00');
    expect(abs($updated['updated_at']->getTimestamp() - time()))->toBeLessThan(10);
    expect($updated['deleted_at'])->toBeNull();
});

test('it respects explicit updated_at on update', function () {
    TimestampTestUserFull::create([
        'id' => 11,
        'name' => 'Kyle Reese',
        'email' => 'kyle@resistance.org',
    ]);

    $explicit = new DateTimeImmutable('2026-06-06 12:00:00');

    TimestampTestUserFull::where(['id' => 11])->update([
        'name' => 'Kyle R.',
        'updated_at' => $explicit,
    ]);

    $updated = TimestampTestUserFull::where(['id' => 11])->first();

    expect($updated['updated_at']->format('Y-m-d H:i:s'))->toBe('2026-06-06 12:00:00');
});

test('it touches updated_at on empty update', function () {
    $oldUpdated = new DateTimeImmutable('2026-01-01 10:00:00');

    TimestampTestUserFull::create([
        'id' => 12,
        'name' => 'Touch Test',
        'email' => 'touch@test.org',
        'created_at' => new DateTimeImmutable('2026-01-01 10:00:00'),
        'updated_at' => $oldUpdated,
    ]);

    TimestampTestUserFull::where(['id' => 12])->update([]);

    $updated = TimestampTestUserFull::where(['id' => 12])->first();

    expect($updated['updated_at']->format('Y-m-d H:i:s'))->not->toBe('2026-01-01 10:00:00');
    expect(abs($updated['updated_at']->getTimestamp() - time()))->toBeLessThan(10);
});

test('it does not set deleted_at on update', function () {
    TimestampTestUserFull::create([
        'id' => 13,
        'name' => 'No Delete On Update',
        'email' => 'nodelete@test.org',
    ]);

    TimestampTestUserFull::where(['id' => 13])->update([
        'name' => 'Still Alive',
    ]);

    $updated = TimestampTestUserFull::where(['id' => 13])->first();

    expect($updated['deleted_at'])->toBeNull();
});

test('it soft deletes by setting deleted_at when deleted_at is in schema', function () {
    TimestampTestUserFull::create([
        'id' => 20,
        'name' => 'To Soft Delete',
        'email' => 'soft@test.org',
    ]);

    $before = TimestampTestUserFull::where(['id' => 20])->first();
    expect($before['deleted_at'])->toBeNull();

    TimestampTestUserFull::where(['id' => 20])->delete();

    $deleted = TimestampTestUserFull::where(['id' => 20])->first();

    expect($deleted)->not->toBeNull();
    expect($deleted['deleted_at'])->toBeInstanceOf(DateTimeImmutable::class);
    expect(abs($deleted['deleted_at']->getTimestamp() - time()))->toBeLessThan(10);
    expect($deleted['created_at'])->toBeInstanceOf(DateTimeImmutable::class);
    expect($deleted['updated_at'])->toBeInstanceOf(DateTimeImmutable::class);
});

test('it hard deletes when deleted_at is not in schema', function () {
    Capsule::connection()->evaluate("
        local space = box.space['app_users']
        if space ~= nil then space:drop() end
    ");

    Schema::create('users', function (Blueprint $table) {
        $table->id('id');
        $table->string('name');
        $table->string('email')->nullable();
    });

    TimestampTestUserNoTimestamps::create([
        'id' => 21,
        'name' => 'To Hard Delete',
        'email' => 'hard@test.org',
    ]);

    TimestampTestUserNoTimestamps::where(['id' => 21])->delete();

    expect(TimestampTestUserNoTimestamps::where(['id' => 21])->first())->toBeNull();
});