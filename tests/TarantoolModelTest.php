<?php

use Illuminate\Database\Capsule\Manager as Capsule;
use Tarantool\Nosql\Schema\Schema;
use Tarantool\Nosql\Schema\Blueprint;

use Tarantool\Nosql\Eloquent\Model;

class TestUser extends Model {

    protected $table = 'users';
    protected $primaryKey = 'id';
    public $incrementing = false;
    public $timestamps = false;

    // Strict explicit schema (Zero-Introspection)
    public array $schema = ['id', 'name', 'email'];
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
    });
});

test('it can create and fetch records via explicit-schema model', function () {
    TestUser::create([
        'id' => 501,
        'name' => 'Test User 501',
        'email' => 'sarah@resistance.org'
    ]);

    $user = TestUser::where(
        ['id' => 501]
        )->first();

    expect($user['name'])->toBe('Test User 501');
    expect($user['email'])->toBe('sarah@resistance.org');
});

test('it can update records via explicit-schema model', function () {
    // Create initial record
    TestUser::create([
        'id' => 502,
        'name' => 'Test User 502',
        'email' => 'john@resistance.org'
    ]);

    // Perform static update via fluent query builder
    TestUser::where(
        ['id' => 502]
        )->update([
        'name' => 'Test User 502 Updated'
    ]);

    $updated = TestUser::where(
        ['id' => 502]
        )->first();
    expect($updated['name'])->toBe('Test User 502 Updated');
});

test('it handles limit correctly with contiguous primary IDs', function () {
    // Create records with contiguous primary IDs
    TestUser::create(['id' => 101, 'name' => 'User One', 'email' => 'one@test.org']);
    TestUser::create(['id' => 102, 'name' => 'User Two', 'email' => 'two@test.org']);
    TestUser::create(['id' => 103, 'name' => 'User Three', 'email' => 'three@test.org']);

    // Query with a limit to fetch a subset of contiguous records from the primary index
    // >= + asc is direct, limit works. limit() with no where() is unbounded and throws.
    $users = TestUser::where(['id' => ['>=' => 101]])->limit(2)->get();

    expect($users)->toBeInstanceOf(\Illuminate\Support\Collection::class);
    expect(count($users))->toBe(2);
    expect($users[0]['id'])->toBe(101);
    expect($users[1]['id'])->toBe(102);
});

test('it handles offset correctly for pagination and skipping', function () {
    // Create sequential records
    TestUser::create(['id' => 201, 'name' => 'Page One', 'email' => 'p1@test.org']);
    TestUser::create(['id' => 202, 'name' => 'Page Two', 'email' => 'p2@test.org']);
    TestUser::create(['id' => 203, 'name' => 'Page Three', 'email' => 'p3@test.org']);

    // Skip the first record and take the next 2
    $users = TestUser::where(['id' => ['>=' => 101]])->limit(2)->offset(1)->get();

    expect($users)->toBeInstanceOf(\Illuminate\Support\Collection::class);
    expect(count($users))->toBe(2);
    expect($users[0]['id'])->toBe(202);
    expect($users[1]['id'])->toBe(203);
});

test('it handles limit seamlessly when resulting primary IDs are non-contiguous', function () {
    // Create records with widely spaced, non-contiguous primary IDs (300, 750, 1500)
    TestUser::create(['id' => 300, 'name' => 'First Non-Contig', 'email' => 'nc1@test.org']);
    TestUser::create(['id' => 750, 'name' => 'Second Non-Contig', 'email' => 'nc2@test.org']);
    TestUser::create(['id' => 1500, 'name' => 'Third Non-Contig', 'email' => 'nc3@test.org']);

    // Query with a limit (Tarantool iterates the primary index sequentially)
    $users = TestUser::where(['id' => ['>=' => 101]])->limit(2)->get();

    expect($users)->toBeInstanceOf(\Illuminate\Support\Collection::class);
    expect(count($users))->toBe(2);
    
    // Verify the primary IDs retrieved are non-contiguous but correctly sliced by the limit
    expect($users[0]['id'])->toBe(300);
    expect($users[1]['id'])->toBe(750);
});

test('it can query records using greater than or equal operator (lower boundary inclusive, forward scan)', function () {
    TestUser::create(['id' => 601, 'name' => 'Test User 601', 'email' => 'alice@test.org']);
    TestUser::create(['id' => 602, 'name' => 'Test User 602', 'email' => 'bob@test.org']);
    TestUser::create(['id' => 603, 'name' => 'Test User 603', 'email' => 'charlie@test.org']);

    // id >= 602 scans forward: returns 602, then 603
    $results = TestUser::where(['id' => ['>=' => 602]])
        ->limit(10)
        ->get();

    expect($results)->toHaveCount(2);
    expect($results[0]['id'])->toBe(602); // Boundary included (first)
    expect($results[1]['id'])->toBe(603);
});

test('it can query records using less than or equal operator (upper boundary inclusive, backward scan)', function () {
    TestUser::create(['id' => 701, 'name' => 'Test User 701', 'email' => 'dave@test.org']);
    TestUser::create(['id' => 702, 'name' => 'Test User 702', 'email' => 'eve@test.org']);
    TestUser::create(['id' => 703, 'name' => 'Test User 703', 'email' => 'frank@test.org']);

    // id <= 702 scans backward: returns 702 (boundary), then 701
    $results = TestUser::where(['id' => ['<=' => 702]])
        ->orderBy('id', 'desc')
        ->limit(10)
        ->get();

    expect($results)->toHaveCount(2);
    expect($results[0]['id'])->toBe(702); // Boundary included (scans backward from 702)
    expect($results[1]['id'])->toBe(701);
});

// test if errors are executed

test('it throws an exception when where clause uses positional arguments instead of an array', function () {
    // This should fail because it violates  strict associative-array standard
    expect(function () {
        TestUser::where('id', 501)->first();
    })->toThrow(\InvalidArgumentException::class, "Tarantool strict standard enforced");
});

test('it throws an exception when attempting to chain multiple where clauses', function () {
    expect(function () {
        TestUser::where(['id' => 501])->where(['name' => 'Test User 501'])->get();
    })->toThrow(\BadMethodCallException::class);
});

test('it throws an error when attempting update->where instead of where->update', function () {
    expect(function () {
        // update() returns a boolean, so calling ->where() on it triggers a PHP error
        TestUser::update(['name' => 'Invalid'])->where(['id' => 501]);
    })->toThrow(\Error::class);
});

test('it throws an exception when attempting to update using any range operator', function () {
    TestUser::create(['id' => 801, 'name' => 'Test User 801', 'email' => 'grace@test.org']);

    expect(fn () => TestUser::where(['id' => ['>=' => 801]])->update(['name' => 'Blocked']))
        ->toThrow(\RuntimeException::class, 'Updates can only be performed using exact-match equality');

    expect(fn () => TestUser::where(['id' => ['<=' => 801]])->update(['name' => 'Blocked']))
        ->toThrow(\RuntimeException::class, 'Updates can only be performed using exact-match equality');
});

use DateTimeImmutable;

class TestUserWithTimestamp extends Model {
    protected $table = 'users';
    protected $primaryKey = 'id';
    public $incrementing = false;
    public $timestamps = false;

    public array $schema = ['id', 'name', 'email', 'created_at'];
}

test('it can store and retrieve native datetime values seamlessly', function () {
    Capsule::connection()->evaluate("
        local space = box.space['app_users']
        if space ~= nil then space:drop() end
    ");

    Schema::create('users', function (Blueprint $table) {
        $table->id('id');
        $table->string('name');
        $table->string('email')->nullable();
        $table->timestamp('created_at')->nullable(); // Changed from datetime() to timestamp()
    });

    $now = new DateTimeImmutable('2026-06-06 12:00:00');

    TestUserWithTimestamp::create([
        'id' => 901,
        'name' => 'Test User 901',
        'email' => 't800@skynet.org',
        'created_at' => $now,
    ]);

    $user = TestUserWithTimestamp::where(['id' => 901])->first();

    expect($user['name'])->toBe('Test User 901');
    expect($user['created_at'])->toBeInstanceOf(DateTimeImmutable::class);
    expect($user['created_at']->format('Y-m-d H:i:s'))->toBe('2026-06-06 12:00:00');
});

test('it can read record attributes via both object property (->) and array key ([]) syntax', function () {
    $created = TestUser::create([
        'id' => 1101,
        'name' => 'Test User 1101',
        'email' => 'sarah@resistance.org',
    ]);

    $fetched = TestUser::where(['id' => 1101])->first();

    // Read via object property (->)
    expect($created->id)->toBe(1101)
        ->and($fetched->id)->toBe(1101)
        ->and($fetched->name)->toBe('Test User 1101')
        ->and($fetched->email)->toBe('sarah@resistance.org')
        // Read via array key ([])
        ->and($fetched['id'])->toBe(1101)
        ->and($fetched['name'])->toBe('Test User 1101')
        ->and($fetched['email'])->toBe('sarah@resistance.org');
});

test('it throws an error when attempting assignment on a returned record', function () {
    TestUser::create([
        'id' => 1102,
        'name' => 'Test User 1102',
        'email' => 'john@resistance.org',
    ]);

    $user = TestUser::where(['id' => 1102])->first();

    // Block existing column assignment ($user->name = val)
    expect(fn () => $user->name = 'Mutated Name')
        ->toThrow(\RuntimeException::class, 'Returned records are read-only');

    // Block arbitrary property assignment ($user->asdfasdf = val)
    expect(fn () => $user->asdfasdf = 'val')
        ->toThrow(\RuntimeException::class, 'Returned records are read-only');

    // Block array key assignment ($user['name'] = val)
    expect(fn () => $user['name'] = 'Mutated Name')
        ->toThrow(\RuntimeException::class, 'Returned records are read-only');
});

class TestUserAutoIncrement extends Model
{
    protected $table = 'users';
    protected $primaryKey = 'id';
    public $incrementing = true;
    public $timestamps = false;

    public array $schema = ['id', 'name', 'email'];
}

test('it autoincrements id when id is omitted via id()', function () {
    $first = TestUserAutoIncrement::create([
        'name' => 'Auto One',
        'email' => 'auto1@test.org',
    ]);

    $second = TestUserAutoIncrement::create([
        'name' => 'Auto Two',
        'email' => 'auto2@test.org',
    ]);

    $third = TestUserAutoIncrement::create([
        'name' => 'Auto Three',
        'email' => 'auto3@test.org',
    ]);

    expect($first->id)->toBe(1);
    expect($second->id)->toBe(2);
    expect($third->id)->toBe(3);

    $fetched = TestUserAutoIncrement::where(['id' => 2])->first();
    expect($fetched['name'])->toBe('Auto Two');
});

test('it autoincrements id for unsignedInteger primary with explicit autoIncrement()', function () {
    Capsule::connection()->evaluate("
        local space = box.space['app_users']
        if space ~= nil then space:drop() end
    ");

    Schema::create('users', function (Blueprint $table) {
        $table->unsignedInteger('id')->primary()->autoIncrement();
        $table->string('name');
        $table->string('email')->nullable();
    });

    $user = TestUserAutoIncrement::create([
        'name' => 'Explicit Auto',
        'email' => 'explicit@test.org',
    ]);

    expect($user->id)->toBe(1);

    $fetched = TestUserAutoIncrement::where(['id' => 1])->first();
    expect($fetched['name'])->toBe('Explicit Auto');
});

test('it can delete records via explicit-schema model', function () {
    TestUser::create([
        'id' => 1201,
        'name' => 'To Delete',
        'email' => 'delete@test.org',
    ]);

    TestUser::create([
        'id' => 1202,
        'name' => 'To Keep',
        'email' => 'keep@test.org',
    ]);

    // Delete by PK only
    TestUser::where(['id' => 1201])->delete();

    expect(TestUser::where(['id' => 1201])->first())->toBeNull();

    // Other record still exists
    $kept = TestUser::where(['id' => 1202])->first();
    expect($kept['name'])->toBe('To Keep');
});

test('it throws an exception when attempting to delete without a where clause', function () {
    expect(fn () => TestUser::limit(1)->delete())
        ->toThrow(\RuntimeException::class, 'Unbounded deletes are strictly prohibited');
});

test('it throws an exception when attempting to delete using a non-primary key', function () {
    TestUser::create([
        'id' => 1203,
        'name' => 'Non PK Delete',
        'email' => 'nonpk@test.org',
    ]);

    expect(fn () => TestUser::where(['email' => 'nonpk@test.org'])->delete())
        ->toThrow(\RuntimeException::class, 'requires an exact-match primary key');

    // Record must still exist, delete was blocked
    expect(TestUser::where(['id' => 1203])->first()['name'])->toBe('Non PK Delete');
});

test('it throws an exception when attempting to delete using a range operator', function () {
    TestUser::create([
        'id' => 1204,
        'name' => 'Range Delete',
        'email' => 'range@test.org',
    ]);

    expect(fn () => TestUser::where(['id' => ['>=' => 1204]])->delete())
        ->toThrow(\RuntimeException::class, 'requires an exact-match primary key');

    expect(TestUser::where(['id' => 1204])->first()['name'])->toBe('Range Delete');
});

test('it does not throw when deleting a non-existent primary key', function () {
    TestUser::create([
        'id' => 1205,
        'name' => 'Still Here',
        'email' => 'still@test.org',
    ]);

    // Should not throw, just no-op in Tarantool
    TestUser::where(['id' => 9999])->delete();

    expect(TestUser::where(['id' => 1205])->first()['name'])->toBe('Still Here');
});

test('it can fetch multiple records using an array list of IDs', function () {
    TestUser::create(['id' => 4601, 'name' => 'Test User 601', 'email' => 'kyle@resistance.org']);
    TestUser::create(['id' => 4602, 'name' => 'Test User 602', 'email' => 'john@resistance.org']);
    TestUser::create(['id' => 4603, 'name' => 'Test User 603', 'email' => 'sarah@resistance.org']);

    $rows = TestUser::where(['id' => [4601, 4603]])->get();

    expect($rows)->toBeInstanceOf(\Illuminate\Support\Collection::class);
    expect($rows)->toHaveCount(2);
    expect($rows->pluck('id')->all())->toBe([4601, 4603]);
});