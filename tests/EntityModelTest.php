<?php

declare(strict_types=1);

use Illuminate\Database\Capsule\Manager as Capsule;
use Tarantool\Nosql\Eloquent\Model;
use Tarantool\Nosql\Query\Builder;
use Tarantool\Nosql\ReadOnlyRecord;
use Tarantool\Nosql\Schema\Blueprint;

class EntityTestUser extends Model
{
    protected $table = 'entity_users';

    protected $primaryKey = 'id';

    public $incrementing = false;

    public $timestamps = false;

    public array $schema = ['id', 'name', 'email'];
}

class EntityTestResource
{
    public function __construct(private $resource)
    {
    }

    public function toArray(): array
    {
        return [
            'id' => $this->resource->id,
            'name' => $this->resource->name,
            'email' => $this->resource->email,
        ];
    }

    public function toJson(): string
    {
        return json_encode(['data' => $this->toArray()]);
    }
}

class EntityTestBasket extends Model
{
    protected $table = 'entity_baskets';

    protected $primaryKey = 'id';

    public $incrementing = false;

    public $timestamps = false;

    public array $schema = ['id', 'items', 'meta'];

    protected $casts = [
        'items' => 'array',
        'meta' => 'json',
    ];
}

class EntityTestBasketResource
{
    public function __construct(private $resource)
    {
    }

    public function toArray(): array
    {
        return [
            'id' => $this->resource->id,
            'items' => $this->resource->items,
            'meta' => $this->resource->meta,
        ];
    }
}

beforeEach(function () {
    Capsule::schema()->dropIfExists('entity_users');

    Capsule::schema()->create('entity_users', function (Blueprint $table) {
        $table->integer('id');
        $table->string('name');
        $table->string('email');
        $table->primary('id');
    });

    EntityTestUser::create([
        'id' => 1,
        'name' => 'Ada',
        'email' => 'ada@test.org',
    ]);

    EntityTestUser::create([
        'id' => 2,
        'name' => 'Bob',
        'email' => 'bob@test.org',
    ]);
});

test('where first returns entity model not ReadOnlyRecord', function () {
    $row = EntityTestUser::where(['id' => 1])->first();

    expect($row)->toBeInstanceOf(EntityTestUser::class);
    expect($row)->not->toBeInstanceOf(ReadOnlyRecord::class);
    expect($row)->toBeInstanceOf(Model::class);
    expect($row->id)->toBe(1);
    expect($row->name)->toBe('Ada');
    expect($row->email)->toBe('ada@test.org');
    expect($row->exists)->toBeTrue();
});

test('find is disabled and where first is the explicit lookup', function () {
    expect(function () {
        EntityTestUser::find(1);
    })->toThrow(BadMethodCallException::class);

    $row = EntityTestUser::where(['id' => 1])->first();

    expect($row)->toBeInstanceOf(EntityTestUser::class);
    expect($row)->not->toBeInstanceOf(ReadOnlyRecord::class);
    expect($row->name)->toBe('Ada');
});

test('get returns array of entity models', function () {
    $rows = EntityTestUser::where(['id' => 1])->get();

    expect($rows)->toBeInstanceOf(\Illuminate\Support\Collection::class);
    expect(count($rows))->toBe(1);
    expect($rows[0])->toBeInstanceOf(EntityTestUser::class);
    expect($rows[0])->not->toBeInstanceOf(ReadOnlyRecord::class);
    expect($rows[0]->name)->toBe('Ada');

    $first = EntityTestUser::where(['id' => 1])->get();
    $second = EntityTestUser::where(['id' => 2])->get();
    $all = $first->merge($second);

    expect($all)->toBeInstanceOf(\Illuminate\Support\Collection::class);
    expect(count($all))->toBe(2);
    foreach ($all as $row) {
        expect($row)->toBeInstanceOf(EntityTestUser::class);
        expect($row)->not->toBeInstanceOf(ReadOnlyRecord::class);
    }
    expect($all[0]->name)->toBe('Ada');
    expect($all[1]->name)->toBe('Bob');
});

test('entity allows reads but blocks assignment', function () {
    $row = EntityTestUser::where(['id' => 1])->first();

    expect($row->name)->toBe('Ada');
    expect($row->getAttribute('name'))->toBe('Ada');
    expect($row['name'])->toBe('Ada');
    expect(isset($row->name))->toBeTrue();

    expect(function () use ($row) {
        $row->name = 'Changed';
    })->toThrow(Exception::class);

    expect(function () use ($row) {
        $row['name'] = 'Changed';
    })->toThrow(Exception::class);

    expect(function () use ($row) {
        unset($row->name);
    })->toThrow(Exception::class);

    expect(function () use ($row) {
        unset($row['name']);
    })->toThrow(Exception::class);

    expect($row->name)->toBe('Ada');
});

test('entity blocks instance mutation operations', function () {
    $row = EntityTestUser::where(['id' => 1])->first();

    expect(function () use ($row) {
        $row->save();
    })->toThrow(Exception::class);

    expect(function () use ($row) {
        $row->push();
    })->toThrow(Exception::class);

    expect(function () use ($row) {
        $row->touch();
    })->toThrow(Exception::class);

    expect(function () use ($row) {
        $row->delete();
    })->toThrow(Exception::class);

    expect(function () use ($row) {
        $row->increment('id');
    })->toThrow(Exception::class);

    expect(function () use ($row) {
        $row->decrement('id');
    })->toThrow(Exception::class);

    expect(function () use ($row) {
        $row->update(['name' => 'Changed']);
    })->toThrow(Exception::class);
});

test('entity toArray toJson and jsonSerialize work', function () {
    $row = EntityTestUser::where(['id' => 1])->first();

    $array = $row->toArray();

    expect($array)->toBe([
        'id' => 1,
        'name' => 'Ada',
        'email' => 'ada@test.org',
    ]);

    $json = $row->toJson();

    expect(json_decode($json, true))->toBe([
        'id' => 1,
        'name' => 'Ada',
        'email' => 'ada@test.org',
    ]);

    $serialized = $row->jsonSerialize();

    expect($serialized)->toBe([
        'id' => 1,
        'name' => 'Ada',
        'email' => 'ada@test.org',
    ]);

    expect(json_encode($row))->toBe($json);
});

test('entity works inside resource like JsonResource', function () {
    $row = EntityTestUser::where(['id' => 1])->first();

    $resource = new EntityTestResource($row);

    expect($resource->toArray())->toBe([
        'id' => 1,
        'name' => 'Ada',
        'email' => 'ada@test.org',
    ]);

    expect(json_decode($resource->toJson(), true))->toBe([
        'data' => [
            'id' => 1,
            'name' => 'Ada',
            'email' => 'ada@test.org',
        ],
    ]);
});

test('builder without model fallback still returns ReadOnlyRecord with toArray', function () {
    $connection = Capsule::connection();

    $database = $connection->getConfig('database');
    $space = $database ? $database . '_' . 'entity_users' : 'entity_users';

    $builder = new Builder($connection, $space, 'id', ['id', 'name', 'email']);

    $row = $builder->where(['id' => 1])->first();

    expect($row)->toBeInstanceOf(ReadOnlyRecord::class);
    expect($row)->not->toBeInstanceOf(EntityTestUser::class);
    expect($row->name)->toBe('Ada');
    expect($row->toArray())->toBe([
        'id' => 1,
        'name' => 'Ada',
        'email' => 'ada@test.org',
    ]);

    $builderForGet = new Builder($connection, $space, 'id', ['id', 'name', 'email']);

    $rows = $builderForGet->where(['id' => 1])->get();

    expect($rows)->toBeInstanceOf(\Illuminate\Support\Collection::class);
    expect(count($rows))->toBe(1);
    expect($rows[0])->toBeInstanceOf(ReadOnlyRecord::class);
    expect($rows[0]->toArray())->toBe([
        'id' => 1,
        'name' => 'Ada',
        'email' => 'ada@test.org',
    ]);
});

test('array cast toArray does not throw json_decode error in resource', function () {
    Capsule::schema()->dropIfExists('entity_baskets');

    Capsule::schema()->create('entity_baskets', function (Blueprint $table) {
        $table->integer('id');
        $table->json('items');
        $table->json('meta');
        $table->primary('id');
    });

    EntityTestBasket::create([
        'id' => 1,
        'items' => ['first' => 'sku-1', 'second' => 'sku-2'],
        'meta' => ['source' => 'checkout', 'total' => 120],
    ]);

    $row = EntityTestBasket::where(['id' => 1])->first();

    expect($row)->toBeInstanceOf(EntityTestBasket::class);
    expect($row->items)->toBe(['first' => 'sku-1', 'second' => 'sku-2']);
    expect($row->meta)->toBe(['source' => 'checkout', 'total' => 120]);

    $array = $row->toArray();

    expect($array)->toBe([
        'id' => 1,
        'items' => ['first' => 'sku-1', 'second' => 'sku-2'],
        'meta' => ['source' => 'checkout', 'total' => 120],
    ]);

    expect(json_decode($row->toJson(), true))->toBe([
        'id' => 1,
        'items' => ['first' => 'sku-1', 'second' => 'sku-2'],
        'meta' => ['source' => 'checkout', 'total' => 120],
    ]);

    $resource = new EntityTestBasketResource($row);

    expect($resource->toArray())->toBe([
        'id' => 1,
        'items' => ['first' => 'sku-1', 'second' => 'sku-2'],
        'meta' => ['source' => 'checkout', 'total' => 120],
    ]);
});