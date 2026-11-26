<?php

declare(strict_types=1);

namespace Tarantool\Nosql\Relations;

use Illuminate\Database\Eloquent\Relations\BelongsTo as BaseBelongsTo;

class BelongsTo extends BaseBelongsTo
{
    protected array $eagerKeys = [];

    public function __construct($query, $child, $foreignKey, $ownerKey, $relation)
    {
        // Do NOT call parent::__construct, it type-hints Eloquent Builder.
        // Set the same properties by hand, so a Builder can be used.
        $this->query = $query;
        $this->child = $child;
        $this->parent = $child;
        $this->foreignKey = $foreignKey;
        $this->ownerKey = $ownerKey;
        $this->relation = $relation;
        $this->related = $query->getModel();
    }

    public function getResults()
    {
        $foreign = $this->child->getAttribute($this->foreignKey);
        if ($foreign === null) return null;
        // Single key, allowed via where().
        return $this->query->where([$this->ownerKey => $foreign])->first();
    }

    public function addEagerConstraints(array $models)
    {
        // Collect keys only, do NOT call where() here.
        // where() is single-condition only, eager needs a batch.
        $keys = [];
        foreach ($models as $model) {
            $v = $model->getAttribute($this->foreignKey);
            if ($v !== null) $keys[] = $v;
        }
        $this->eagerKeys = array_values(array_unique($keys));
    }

    public function getEager()
    {
        if ($this->eagerKeys === []) return collect([]);
        // One Lua evaluate(), not where().
        return $this->query->getByKeys($this->ownerKey, $this->eagerKeys);
    }

    public function match(array $models, $results, $relation)
    {
        $dictionary = [];
        foreach ($results as $result) {
            $dictionary[$result->getAttribute($this->ownerKey)] = $result;
        }
        foreach ($models as $model) {
            $key = $model->getAttribute($this->foreignKey);
            $model->setRelation($relation, $dictionary[$key] ?? null);
        }
        return $models;
    }
}
