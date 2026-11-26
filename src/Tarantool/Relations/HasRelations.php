<?php

declare(strict_types=1);

namespace Tarantool\Nosql\Relations;

use Tarantool\Nosql\Query\Builder;

trait HasRelations
{
    // For MySQL models like Order, when the related model is Tarantool.
    // When the related model is SQL, fall back to parent, so SQL relations keep working.
    protected function newBelongsTo($query, $child, $foreignKey, $ownerKey, $relation)
    {
        if ($query instanceof Builder) {
            return new BelongsTo($query, $child, $foreignKey, $ownerKey, $relation);
        }
        return parent::newBelongsTo($query, $child, $foreignKey, $ownerKey, $relation);
    }

    protected function newHasOne($query, $parent, $foreignKey, $localKey)
    {
        if ($query instanceof Builder) {
            return new HasOne($query, $parent, $foreignKey, $localKey);
        }
        return parent::newHasOne($query, $parent, $foreignKey, $localKey);
    }

    protected function newHasMany($query, $parent, $foreignKey, $localKey)
    {
        if ($query instanceof Builder) {
            return new HasMany($query, $parent, $foreignKey, $localKey);
        }
        return parent::newHasMany($query, $parent, $foreignKey, $localKey);
    }

    protected function newBelongsToMany($query, $parent, $table, $foreignPivotKey, $relatedPivotKey, $parentKey, $relatedKey, $relationName = null)
    {
        if ($query instanceof Builder) {
            return new BelongsToMany($query, $parent, $table, $foreignPivotKey, $relatedPivotKey, $parentKey, $relatedKey, $relationName);
        }
        return parent::newBelongsToMany($query, $parent, $table, $foreignPivotKey, $relatedPivotKey, $parentKey, $relatedKey, $relationName);
    }

    protected function newMorphTo($query, $parent, $foreignKey, $ownerKey, $type, $relation)
    {
        if ($query instanceof Builder) {
            return new MorphTo($query, $parent, $foreignKey, $ownerKey, $type, $relation);
        }
        return parent::newMorphTo($query, $parent, $foreignKey, $ownerKey, $type, $relation);
    }

    protected function newMorphOne($query, $parent, $type, $id, $localKey)
    {
        if ($query instanceof Builder) {
            return new MorphOne($query, $parent, $type, $id, $localKey);
        }
        return parent::newMorphOne($query, $parent, $type, $id, $localKey);
    }

    protected function newMorphMany($query, $parent, $type, $id, $localKey)
    {
        if ($query instanceof Builder) {
            return new MorphMany($query, $parent, $type, $id, $localKey);
        }
        return parent::newMorphMany($query, $parent, $type, $id, $localKey);
    }

    protected function newHasOneThrough($query, $parent, $throughParent, $firstKey, $secondKey, $localKey, $localThroughKey)
    {
        if ($query instanceof Builder) {
            return new HasOneThrough($query, $parent, $throughParent, $firstKey, $secondKey, $localKey, $localThroughKey);
        }
        return parent::newHasOneThrough($query, $parent, $throughParent, $firstKey, $secondKey, $localKey, $localThroughKey);
    }

    protected function newHasManyThrough($query, $parent, $throughParent, $firstKey, $secondKey, $localKey, $localThroughKey)
    {
        if ($query instanceof Builder) {
            return new HasManyThrough($query, $parent, $throughParent, $firstKey, $secondKey, $localKey, $localThroughKey);
        }
        return parent::newHasManyThrough($query, $parent, $throughParent, $firstKey, $secondKey, $localKey, $localThroughKey);
    }
}
