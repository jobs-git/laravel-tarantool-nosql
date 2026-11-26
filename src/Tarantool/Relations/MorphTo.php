<?php

declare(strict_types=1);

namespace Tarantool\Nosql\Relations;

use Illuminate\Database\Eloquent\Relations\MorphTo as BaseMorphTo;

class MorphTo extends BaseMorphTo
{
    protected array $eagerLoads = [];

    public function __construct($query, $parent, $foreignKey, $ownerKey, $type, $relation)
    {
        // Do NOT call parent::__construct, it type-hints Eloquent Builder.
        $this->query = $query;
        $this->parent = $parent;
        $this->child = $parent;
        $this->foreignKey = $foreignKey;
        $this->ownerKey = $ownerKey;
        $this->morphType = $type;
        $this->relation = $relation;
        $this->related = $query->getModel();
    }

    public function getResults()
    {
        $type = $this->child->getAttribute($this->morphType);
        $id = $this->child->getAttribute($this->foreignKey);
        if (! $type || $id === null) return null;
        $instance = $this->createModelByType($type);
        if (! method_exists($instance, 'newTarantoolBuilder')) return null;
        // Single key, allowed via where().
        return $instance->newTarantoolBuilder()->where(['id' => $id])->first();
    }

    public function addEagerConstraints(array $models)
    {
        // Group by type, collect keys only, do NOT call where() here.
        $this->eagerLoads = [];
        foreach ($models as $model) {
            $type = $model->getAttribute($this->morphType);
            $id = $model->getAttribute($this->foreignKey);
            if (! $type || $id === null) continue;
            $this->eagerLoads[$type][] = $id;
        }
    }

    public function getEager()
    {
        $results = collect([]);
        foreach ($this->eagerLoads as $type => $ids) {
            $instance = $this->createModelByType($type);
            if (! method_exists($instance, 'newTarantoolBuilder')) continue;
            // One Lua evaluate() per type, not where() with array.
            $found = $instance->newTarantoolBuilder()->getByKeys('id', array_values(array_unique($ids)));
            $results = $results->merge($found);
        }
        return $results;
    }
}
