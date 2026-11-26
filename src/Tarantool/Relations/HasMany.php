<?php

declare(strict_types=1);

namespace Tarantool\Nosql\Relations;

use Illuminate\Database\Eloquent\Relations\HasMany as BaseHasMany;

class HasMany extends BaseHasMany
{
    protected array $eagerKeys = [];

    public function __construct($query, $parent, $foreignKey, $localKey)
    {
        // Do NOT call parent::__construct, it type-hints Eloquent Builder.
        $this->query = $query;
        $this->parent = $parent;
        $this->foreignKey = $this->plain($foreignKey);
        $this->localKey = $localKey;
        $this->related = $query->getModel();
    }

    protected function plain(string $column): string
    {
        $pos = strrpos($column, '.');
        return $pos === false ? $column : substr($column, $pos + 1);
    }

    public function getResults()
    {
        $local = $this->parent->getAttribute($this->localKey);
        if ($local === null) return collect([]);
        // Builder::get() returns array for normal path, wrap it.
        // Single key, allowed via where().
        return collect($this->query->where([$this->foreignKey => $local])->get());
    }

    public function addEagerConstraints(array $models)
    {
        // Collect keys only, do NOT call where() here.
        $keys = [];
        foreach ($models as $model) {
            $v = $model->getAttribute($this->localKey);
            if ($v !== null) $keys[] = $v;
        }
        $this->eagerKeys = array_values(array_unique($keys));
    }

    public function getEager()
    {
        if ($this->eagerKeys === []) return collect([]);
        // One Lua evaluate(), not where().
        return $this->query->getByKeys($this->foreignKey, $this->eagerKeys);
    }

    public function match(array $models, $results, $relation)
    {
        $dictionary = [];
        foreach ($results as $result) {
            $dictionary[$result->getAttribute($this->foreignKey)][] = $result;
        }
        foreach ($models as $model) {
            $key = $model->getAttribute($this->localKey);
            $model->setRelation($relation, collect($dictionary[$key] ?? []));
        }
        return $models;
    }
}
