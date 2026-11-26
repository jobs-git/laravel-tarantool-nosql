<?php

declare(strict_types=1);

namespace Tarantool\Nosql\Relations;

use Illuminate\Database\Eloquent\Relations\HasOneThrough as BaseHasOneThrough;

class HasOneThrough extends BaseHasOneThrough
{
    protected array $eagerKeys = [];

    public function __construct($query, $parent, $throughParent, $firstKey, $secondKey, $localKey, $localThroughKey)
    {
        // Do NOT call parent::__construct, it type-hints Eloquent Builder.
        $this->query = $query;
        $this->parent = $parent;
        $this->throughParent = $throughParent;
        $this->firstKey = $firstKey;
        $this->secondKey = $secondKey;
        $this->localKey = $localKey;
        $this->localThroughKey = $localThroughKey;
        $this->related = $query->getModel();
    }

    public function getResults()
    {
        $local = $this->parent->getAttribute($this->localKey);
        if ($local === null) return null;
        // Step 1: through batch, one Lua evaluate().
        $through = $this->throughParent->newTarantoolBuilder()->getByKeys($this->firstKey, [$local]);
        if ($through->isEmpty()) return null;
        $throughIds = $through->map(fn ($t) => $t->getAttribute($this->localThroughKey))->values()->all();
        // Step 2: related batch, one Lua evaluate().
        return $this->query->getByKeys($this->secondKey, $throughIds)->first();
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
        // Step 1: through batch, one Lua evaluate().
        $through = $this->throughParent->newTarantoolBuilder()->getByKeys($this->firstKey, $this->eagerKeys);
        $throughIds = $through->map(fn ($t) => $t->getAttribute($this->localThroughKey))->values()->all();
        if ($throughIds === []) return collect([]);
        // Step 2: related batch, one Lua evaluate().
        return $this->query->getByKeys($this->secondKey, array_values(array_unique($throughIds)));
    }
}
