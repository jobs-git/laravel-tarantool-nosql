<?php

declare(strict_types=1);

use Illuminate\Queue\SerializesModels;
use Tarantool\Nosql\Eloquent\Model;
use Tarantool\Nosql\Query\Builder;

class TestRestorationModel extends Model
{
    protected $table = 'test_restorations';
    protected $schema = ['id', 'status', 'key'];
    protected $primaryKey = 'id';
    public $incrementing = true;
    public $timestamps = false;
}

class FakeRestorationModel extends Model
{
    protected $table = 'test_restorations';
    protected $schema = ['id', 'status', 'key'];
    protected $primaryKey = 'id';
    public $incrementing = true;
    public $timestamps = false;

    public function newQueryForRestoration($ids)
    {
        return new FakeRestorationBuilder($this, $ids);
    }

    public function loadMissing($relations)
    {
        return $this;
    }

    public function newQueryWithoutRelationships()
    {
        return new FakeRestorationBuilder($this, []);
    }
}

class FakeRestorationBuilder
{
    public $eagerLoad = [];

    public function __construct(public $model, public $ids) {}

    public function __call($method, $args)
    {
        return $this;
    }

    public function getEagerLoads()
    {
        return $this->eagerLoad;
    }

    public function setEagerLoads(array $eagerLoad)
    {
        $this->eagerLoad = $eagerLoad;

        return $this;
    }

    public function with($relations)
    {
        return $this;
    }

    public function firstOrFail()
    {
        $id = is_array($this->ids) ? ($this->ids[0] ?? 999001) : $this->ids;

        $m = new FakeRestorationModel;
        $m->setRawAttributes([
            'id' => $id,
            'status' => 'searching',
            'key' => 'test-key',
        ], true);
        $m->exists = true;

        return $m;
    }
}

class RestorationTestJob
{
    use SerializesModels;

    public function __construct(public FakeRestorationModel $item) {}
}

test('builder supports every method Laravel calls during SerializesModels restoration', function () {
    $builder = TestRestorationModel::query();

    expect($builder)->toBeInstanceOf(Builder::class);

    $required = [
        'withCount',
        'with',
        'without',
        'withAggregate',
        'useWritePdo',
        'withoutGlobalScopes',
        'withoutGlobalScope',
        'withGlobalScopes',
        'whereKey',
        'whereKeyNot',
        'firstOrFail',
        'getEagerLoads',
        'setEagerLoads',
    ];

    foreach ($required as $method) {
        expect(method_exists($builder, $method))
            ->toBeTrue("Tarantool Builder is missing {$method}() - restoration will crash");
    }
});

test('builder withCount is fluent and does not throw', function () {
    $builder = TestRestorationModel::query();

    expect($builder->withCount('widgets'))->toBe($builder);
    expect($builder->withCount(['widgets' => fn ($q) => $q]))->toBe($builder);
    expect($builder->withCount('widgets', fn ($q) => $q))->toBe($builder);
});

test('builder with / without / withAggregate / useWritePdo are fluent', function () {
    $builder = TestRestorationModel::query();

    expect($builder->with('widgets'))->toBe($builder);
    expect($builder->without('widgets'))->toBe($builder);
    expect($builder->withAggregate('widgets', 'id', 'count'))->toBe($builder);
    expect($builder->useWritePdo())->toBe($builder);
    expect($builder->withoutGlobalScopes())->toBe($builder);
    expect($builder->withoutGlobalScope('any'))->toBe($builder);
    expect($builder->withGlobalScopes([]))->toBe($builder);
    expect($builder->getEagerLoads())->toBeArray();
});

test('model newQueryForRestoration works', function () {
    $query = (new TestRestorationModel)->newQueryForRestoration([1]);

    expect(fn () => $query->useWritePdo())->not->toThrow(Throwable::class);
    expect(fn () => (new TestRestorationModel)->newQueryForRestoration([1, 2])->useWritePdo())->not->toThrow(Throwable::class);
});

test('job using SerializesModels can be unserialized without withCount crash', function () {
    $item = new FakeRestorationModel;
    $item->setRawAttributes([
        'id' => 999001,
        'status' => 'searching',
        'key' => 'test-key',
    ], true);
    $item->exists = true;

    $wrapper = new RestorationTestJob($item);

    $restored = unserialize(serialize($wrapper));

    expect($restored)->toBeInstanceOf(RestorationTestJob::class);
    expect((int) $restored->item['id'])->toBe(999001);
});