<?php

declare(strict_types=1);

namespace Tarantool\Nosql\Relations;

use Illuminate\Database\Eloquent\Relations\HasManyThrough as BaseHasManyThrough;

class HasManyThrough extends BaseHasManyThrough
{
    protected array $eagerKeys = [];
    protected array $throughMap = [];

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
        if ($local === null) return collect([]);
        // Step 1: through batch, one Lua evaluate().
        $through = $this->throughParent->newTarantoolBuilder()->getByKeys($this->firstKey, [$local]);
        $throughIds = $through->map(fn ($t) => $t->getAttribute($this->localThroughKey))->values()->all();
        if ($throughIds === []) return collect([]);
        // Step 2: related batch, one Lua evaluate().
        return $this->query->getByKeys($this->secondKey, array_values(array_unique($throughIds)));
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
        $map = [];
        $throughIds = [];
        foreach ($through as $t) {
            $fk = $t->getAttribute($this->firstKey);
            $tid = $t->getAttribute($this->localThroughKey);
            if ($fk === null || $tid === null) continue;
            $map[$fk][] = $tid;
            $throughIds[] = $tid;
        }
        $this->throughMap = $map;
        if ($throughIds === []) return collect([]);
        // Step 2: related batch, one Lua evaluate().
        return $this->query->getByKeys($this->secondKey, array_values(array_unique($throughIds)));
    }

    public function match(array $models, $results, $relation)
    {
        // Through -> related dictionary, then parent -> through -> related.
        $byThrough = [];
        foreach ($results as $r) {
            $byThrough[$r->getAttribute($this->secondKey)][] = $r;
        }
        foreach ($models as $m) {
            $k = $m->getAttribute($this->localKey);
            $tids = $this->throughMap[$k] ?? [];
            $matched = [];
            foreach ($tids as $tid) {
                foreach ($byThrough[$tid] ?? [] as $r) $matched[] = $r;
            }
            $m->setRelation($relation, collect($matched));
        }
        return $models;
    }
}
