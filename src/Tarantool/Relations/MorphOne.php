<?php

declare(strict_types=1);

namespace Tarantool\Nosql\Relations;

use Illuminate\Database\Eloquent\Relations\MorphOne as BaseMorphOne;

class MorphOne extends BaseMorphOne
{
    protected array $eagerKeys = [];

    public function __construct($query, $parent, $type, $id, $localKey)
    {
        // Do NOT call parent::__construct, it type-hints Eloquent Builder.
        $this->query = $query;
        $this->parent = $parent;
        $this->foreignKey = $this->plain($id);
        $this->morphType = $this->plain($type);
        $this->localKey = $localKey;
        $this->related = $query->getModel();
        // FIXED: Laravel sets morphClass from the parent via getMorphClass().
        // Our custom constructor did not, so the type filter never matched.
        // Example: parent RelTransaction -> morphClass RelTransaction::class,
        // which is exactly what is stored in imageable_type / commentable_type.
        $this->morphClass = $parent->getMorphClass();
    }
    protected function plain(string $column): string
    {
        $pos = strrpos($column, '.');
        return $pos === false ? $column : substr($column, $pos + 1);
    }
    public function getResults()
    {
        $local = $this->parent->getAttribute($this->localKey);
        if ($local === null) return null;
        // Single condition only: Builder forbids multi-where. Use type via
        // getByKeys on foreign key, then filter type in PHP.
        $found = $this->query->getByKeys($this->foreignKey, [$local]);
        foreach ($found as $row) {
            if ($row->getAttribute($this->morphType) === $this->morphClass) return $row;
        }
        return null;
    }

    public function addEagerConstraints(array $models)
    {
        // Collect keys only, do NOT call where() here.
        $keys = [];
        foreach ($models as $m) {
            $v = $m->getAttribute($this->localKey);
            if ($v !== null) $keys[] = $v;
        }
        $this->eagerKeys = array_values(array_unique($keys));
    }

    public function getEager()
    {
        if ($this->eagerKeys === []) return collect([]);
        // One Lua evaluate(), then filter type in PHP.
        $all = $this->query->getByKeys($this->foreignKey, $this->eagerKeys);
        return $all->filter(fn ($r) => $r->getAttribute($this->morphType) === $this->morphClass)->values();
    }

    public function match(array $models, $results, $relation)
    {
        $dict = [];
        foreach ($results as $r) {
            $dict[$r->getAttribute($this->foreignKey)] = $r;
        }
        foreach ($models as $m) {
            $k = $m->getAttribute($this->localKey);
            $m->setRelation($relation, $dict[$k] ?? null);
        }
        return $models;
    }
}
