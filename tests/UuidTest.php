<?php

use Illuminate\Database\Capsule\Manager as Capsule;
use Tarantool\Client\Exception\RequestFailed;
use Tarantool\Nosql\Eloquent\Model;
use Tarantool\Nosql\Schema\Blueprint;
use Tarantool\Nosql\Schema\Schema;
use Tarantool\Nosql\Support\Uuid;

class UuidTestModel extends Model
{
    protected $table = 'test_uuids';
    protected $primaryKey = 'id';
    public $incrementing = false;
    public $timestamps = false;
    public array $schema = ['id', 'user_uuid', 'name'];
    protected $casts = [
        'id' => 'integer',
        'user_uuid' => 'uuid',
        'name' => 'string',
    ];
    protected $guarded = [];
}

class NoCastUuidTestModel extends Model
{
    protected $table = 'test_uuids';
    protected $primaryKey = 'id';
    public $incrementing = false;
    public $timestamps = false;
    public array $schema = ['id', 'user_uuid', 'name'];
    protected $casts = [
        'id' => 'integer',
        'name' => 'string',
    ];
    protected $guarded = [];
}

class UuidPrimaryTestModel extends Model
{
    protected $table = 'test_uuid_primary';
    protected $primaryKey = 'id';
    protected $keyType = 'string';
    public $incrementing = false;
    public $timestamps = false;
    public array $schema = ['id', 'name'];
    protected $casts = [
        'id' => 'uuid',
        'name' => 'string',
    ];
    protected $guarded = [];
}

class UuidAlterTestModel extends Model
{
    protected $table = 'test_uuid_alter';
    protected $primaryKey = 'id';
    public $incrementing = false;
    public $timestamps = false;
    public array $schema = ['id', 'name', 'user_uuid', 'service_uuid'];
    protected $casts = [
        'id' => 'integer',
        'name' => 'string',
        'user_uuid' => 'uuid',
        'service_uuid' => 'uuid',
    ];
    protected $guarded = [];
}

beforeEach(function () {
    Schema::dropIfExists('test_uuids');
    Schema::create('test_uuids', function (Blueprint $table) {
        $table->id('id');
        $table->uuid('user_uuid')->unique()->nullable();
        $table->string('name');
    });

    Schema::dropIfExists('test_uuid_primary');
    Schema::create('test_uuid_primary', function (Blueprint $table) {
        $table->uuid('id');
        $table->string('name');
        $table->primary('id');
    });
});

afterEach(function () {
    Schema::dropIfExists('test_uuids');
    Schema::dropIfExists('test_uuid_primary');
});

test('uuid string writes native uuid and reads back as string', function () {
    $uuid = 'f6423bdf-b49e-4913-b361-0740c9702e4b';

    $created = UuidTestModel::create([
        'id' => 1,
        'user_uuid' => $uuid,
        'name' => 'James',
    ]);

    expect($created->user_uuid)->toBeString();
    expect($created->user_uuid)->toBe($uuid);

    $row = UuidTestModel::where(['id' => 1])->first();

    expect($row)->not->toBeNull();
    expect($row->user_uuid)->toBeString();
    expect($row->user_uuid)->not->toBeInstanceOf(Uuid::class);
    expect($row->user_uuid)->toBe($uuid);
    expect($row->toArray()['user_uuid'])->toBe($uuid);
    expect(json_decode($row->toJson(), true)['user_uuid'])->toBe($uuid);

    // Proof from Tarantool side: stored value is native uuid cdata,
    // format type is uuid, secondary index part type is uuid.
    $result = Capsule::connection()->evaluate("
        local space = box.space.app_test_uuids
        local tuple = space:get(1)
        return {
            value_type = type(tuple[2]),
            value = tostring(tuple[2]),
            format_type = space:format()[2].type,
            index_type = space.index.user_uuid.parts[1].type,
        }
    ");
    $info = is_array($result) && isset($result[0]) && is_array($result[0])
        ? $result[0]
        : $result;

    expect($info['value_type'])->toBe('cdata');
    expect($info['value'])->toBe($uuid);
    expect($info['format_type'])->toBe('uuid');
    expect($info['index_type'])->toBe('uuid');
});

test('where by uuid string finds the row via secondary index', function () {
    $uuid = '019d1234-5678-4abc-9def-0123456789ab';

    UuidTestModel::create([
        'id' => 1,
        'user_uuid' => $uuid,
        'name' => 'James',
    ]);

    $row = UuidTestModel::where(['user_uuid' => $uuid])->first();

    expect($row)->not->toBeNull();
    expect($row->id)->toBe(1);
    expect($row->name)->toBe('James');
    expect($row->user_uuid)->toBe($uuid);
});

test('uppercase uuid writes and reads back lowercase, where uppercase still finds it', function () {
    $lower = 'f6423bdf-b49e-4913-b361-0740c9702e4b';
    $upper = strtoupper($lower);

    UuidTestModel::create([
        'id' => 1,
        'user_uuid' => $upper,
        'name' => 'James',
    ]);

    $row = UuidTestModel::where(['user_uuid' => $upper])->first();

    expect($row)->not->toBeNull();
    expect($row->user_uuid)->toBe($lower);
});

test('Support Uuid object writes and reads back as string', function () {
    $uuid = '019d1234-5678-4abc-9def-0123456789ab';

    UuidTestModel::create([
        'id' => 1,
        'user_uuid' => new Uuid($uuid),
        'name' => 'James',
    ]);

    $row = UuidTestModel::where(['id' => 1])->first();

    expect($row->user_uuid)->toBeString();
    expect($row->user_uuid)->toBe($uuid);
});

test('uuid without cast: object writes native and reads string, string is rejected by Tarantool', function () {
    $uuid = '019d1234-5678-4abc-9def-0123456789ab';

    NoCastUuidTestModel::create([
        'id' => 1,
        'user_uuid' => new Uuid($uuid),
        'name' => 'James',
    ]);

    $row = NoCastUuidTestModel::where(['id' => 1])->first();

    expect($row->user_uuid)->toBeString();
    expect($row->user_uuid)->toBe($uuid);

    expect(function () use ($uuid) {
        NoCastUuidTestModel::create([
            'id' => 2,
            'user_uuid' => $uuid,
            'name' => 'String Uuid',
        ]);
    })->toThrow(RequestFailed::class, 'expected uuid');
});

test('invalid uuid string throws on create and on where', function () {
    expect(function () {
        UuidTestModel::create([
            'id' => 1,
            'user_uuid' => 'not-a-uuid',
            'name' => 'James',
        ]);
    })->toThrow(InvalidArgumentException::class, 'invalid uuid');

    expect(fn () => UuidTestModel::where(['user_uuid' => 'not-a-uuid'])->first())
        ->toThrow(InvalidArgumentException::class, 'invalid uuid');
});

test('null uuid writes and reads back null', function () {
    UuidTestModel::create([
        'id' => 1,
        'user_uuid' => null,
        'name' => 'No Uuid',
    ]);

    $row = UuidTestModel::where(['id' => 1])->first();

    expect($row)->not->toBeNull();
    expect($row->user_uuid)->toBeNull();
});

test('update changes uuid and secondary index lookup follows', function () {
    $old = '019d1234-5678-4abc-9def-0123456789ab';
    $new = 'f6423bdf-b49e-4913-b361-0740c9702e4b';

    UuidTestModel::create([
        'id' => 1,
        'user_uuid' => $old,
        'name' => 'James',
    ]);

    UuidTestModel::where(['id' => 1])->update(['user_uuid' => $new]);

    expect(UuidTestModel::where(['user_uuid' => $old])->first())->toBeNull();

    $row = UuidTestModel::where(['user_uuid' => $new])->first();

    expect($row)->not->toBeNull();
    expect($row->id)->toBe(1);
    expect($row->user_uuid)->toBe($new);
});

test('getByKeys accepts uuid strings and returns string uuids', function () {
    $uuid1 = '019d1234-5678-4abc-9def-0123456789ab';
    $uuid2 = 'f6423bdf-b49e-4913-b361-0740c9702e4b';

    UuidTestModel::create(['id' => 1, 'user_uuid' => $uuid1, 'name' => 'One']);
    UuidTestModel::create(['id' => 2, 'user_uuid' => $uuid2, 'name' => 'Two']);

    $builder = (new UuidTestModel)->newTarantoolBuilder();
    $rows = $builder->getByKeys('user_uuid', [$uuid2, $uuid1]);

    expect($rows)->toHaveCount(2);
    expect($rows->pluck('user_uuid')->all())
        ->toEqualCanonicalizing([$uuid1, $uuid2]);

    foreach ($rows as $row) {
        expect($row->user_uuid)->toBeString();
    }
});

test('Model hydrate returns uuid as string, never object', function () {
    $uuid = '019d1234-5678-4abc-9def-0123456789ab';

    $model = UuidTestModel::hydrate([
        ['id' => 1, 'user_uuid' => new Uuid($uuid), 'name' => 'James'],
    ])->first();

    expect($model->user_uuid)->toBeString();
    expect($model->user_uuid)->toBe($uuid);
});

test('uuid primary key create where update delete all work with string', function () {
    $uuid = 'f6423bdf-b49e-4913-b361-0740c9702e4b';

    $created = UuidPrimaryTestModel::create([
        'id' => $uuid,
        'name' => 'James',
    ]);

    expect($created->id)->toBeString();
    expect($created->id)->toBe($uuid);

    $row = UuidPrimaryTestModel::where(['id' => $uuid])->first();

    expect($row)->not->toBeNull();
    expect($row->id)->toBe($uuid);
    expect($row->name)->toBe('James');

    UuidPrimaryTestModel::where(['id' => $uuid])->update(['name' => 'James Updated']);

    $updated = UuidPrimaryTestModel::where(['id' => $uuid])->first();

    expect($updated->name)->toBe('James Updated');

    UuidPrimaryTestModel::where(['id' => $uuid])->delete();

    expect(UuidPrimaryTestModel::where(['id' => $uuid])->first())->toBeNull();
});

test('schema table nullable uuid index and unique accept multiple nulls', function () {
    Schema::dropIfExists('test_uuid_alter');

    Schema::create('test_uuid_alter', function (Blueprint $table) {
        $table->id();
        $table->string('name');
    });

    Schema::table('test_uuid_alter', function (Blueprint $table) {
        $table->uuid('user_uuid')->nullable()->unique();
        $table->uuid('service_uuid')->nullable()->index();
    });

    $uuid = '11111111-1111-4111-8111-111111111111';

    UuidAlterTestModel::create([
        'id' => 1,
        'name' => 'a',
        'user_uuid' => null,
        'service_uuid' => null,
    ]);

    UuidAlterTestModel::create([
        'id' => 2,
        'name' => 'b',
        'user_uuid' => null,
        'service_uuid' => null,
    ]);

    UuidAlterTestModel::create([
        'id' => 3,
        'name' => 'c',
        'user_uuid' => $uuid,
        'service_uuid' => $uuid,
    ]);

    expect(UuidAlterTestModel::whereNull('user_uuid')->count())->toBe(2);
    expect(UuidAlterTestModel::whereNull('service_uuid')->count())->toBe(2);
    expect(UuidAlterTestModel::where(['user_uuid' => $uuid])->count())->toBe(1);

    expect(fn () => UuidAlterTestModel::create([
        'id' => 4,
        'name' => 'd',
        'user_uuid' => $uuid,
        'service_uuid' => null,
    ]))->toThrow(\Exception::class);

    Schema::dropIfExists('test_uuid_alter');
});