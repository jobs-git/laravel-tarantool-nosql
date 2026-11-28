<?php

declare(strict_types=1);

namespace Tarantool\Nosql\Relations;

use Illuminate\Database\Eloquent\Relations\BelongsToMany as BaseBelongsToMany;
use Tarantool\Nosql\Query\Builder;

class BelongsToMany extends BaseBelongsToMany
{
    protected array $eagerParentKeys = [];
    protected array $pivotMap = [];

    public function __construct($query, $parent, $table, $foreignPivotKey, $relatedPivotKey, $parentKey, $relatedKey, $relationName = null)
    {
        // Do NOT call parent::__construct, it type-hints Eloquent Builder.
        $this->query = $query;
        $this->parent = $parent;
        $this->table = $table;
        $this->foreignPivotKey = $foreignPivotKey;
        $this->relatedPivotKey = $relatedPivotKey;
        $this->parentKey = $parentKey;
        $this->relatedKey = $relatedKey;
        $this->relationName = $relationName;
        $this->related = $query->getModel();
    }

    protected function pivotValue($row, string $key): mixed
    {
        // Missing pivot row can come back as false, skip it.
        if ($row === false || $row === null) {
            return null;
        }
        if (is_array($row)) {
            return $row[$key] ?? null;
        }
        if (is_object($row)) {
            if (method_exists($row, 'getAttribute')) {
                return $row->getAttribute($key);
            }
            if (isset($row[$key])) {
                return $row[$key];
            }
            return $row->{$key} ?? null;
        }

        return null;
    }

    public function newPivotQuery(): Builder
    {
        $conn = $this->query->getConnection();
        // Pivot space has schema [foreignPivotKey, relatedPivotKey].
        // modelClass null -> ReadOnlyRecord, we only read two columns.
        return new Builder(
            $conn,
            $this->table,
            $this->foreignPivotKey,
            [$this->foreignPivotKey, $this->relatedPivotKey],
            null
        );
    }

    public function getResults()
    {
        $parentKey = $this->parent->getAttribute($this->parentKey);
        if ($parentKey === null) return collect([]);
        // Single parent: pivot via where() single key is allowed.
        $pivotRows = $this->newPivotQuery()->where([$this->foreignPivotKey => $parentKey])->get();
        $relatedIds = [];
        foreach ($pivotRows as $row) {
            $v = $this->pivotValue($row, $this->relatedPivotKey);
            if ($v !== null) $relatedIds[] = $v;
        }
        if ($relatedIds === []) return collect([]);
        // One Lua evaluate() for related, not where() with array.
        return $this->query->getByKeys($this->relatedKey, array_values(array_unique($relatedIds)));
    }

    public function addEagerConstraints(array $models)
    {
        // Collect keys only, do NOT call where() here.
        $keys = [];
        foreach ($models as $model) {
            $v = $model->getAttribute($this->parentKey);
            if ($v !== null) $keys[] = $v;
        }
        $this->eagerParentKeys = array_values(array_unique($keys));
    }

    public function getEager()
    {
        if ($this->eagerParentKeys === []) return collect([]);
        // Pivot batch via getByKeys, one Lua evaluate().
        $pivotRows = $this->newPivotQuery()->getByKeys($this->foreignPivotKey, $this->eagerParentKeys);
        $relatedIds = [];
        $map = [];
        foreach ($pivotRows as $row) {
            $fk = $this->pivotValue($row, $this->foreignPivotKey);
            $rk = $this->pivotValue($row, $this->relatedPivotKey);
            if ($fk === null || $rk === null) continue;
            $relatedIds[] = $rk;
            $map[$fk][] = $rk;
        }
        $this->pivotMap = $map;
        if ($relatedIds === []) return collect([]);
        return $this->query->getByKeys($this->relatedKey, array_values(array_unique($relatedIds)));
    }

    public function match(array $models, $results, $relation)
    {
        $dict = [];
        foreach ($results as $r) {
            $dict[$r->getAttribute($this->relatedKey)] = $r;
        }
        foreach ($models as $model) {
            $key = $model->getAttribute($this->parentKey);
            $ids = $this->pivotMap[$key] ?? [];
            $matched = [];
            foreach ($ids as $id) {
                if (isset($dict[$id])) $matched[] = $dict[$id];
            }
            $model->setRelation($relation, collect($matched));
        }
        return $models;
    }
}