<?php

declare(strict_types=1);

namespace Tarantool\Nosql\Models;

use Tarantool\Nosql\Eloquent\Model;

class PersonalAccessToken extends Model
{
    protected $table = 'personal_access_tokens';

    protected $primaryKey = 'id';

    public $incrementing = false;

    public $timestamps = false;

    public array $schema = [
        'id',
        'tokenable_type',
        'tokenable_id',
        'name',
        'token',
        'abilities',
        'last_used_at',
        'expires_at',
        'created_at',
        'updated_at',
    ];

    protected $casts = [
        'id' => 'integer',
        'tokenable_type' => 'string',
        'tokenable_id' => 'integer',
        'name' => 'string',
        'token' => 'string',
        'abilities' => 'array',
        'last_used_at' => 'datetime',
        'expires_at' => 'datetime',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    protected $hidden = [
        'token',
    ];

    public function can($ability): bool
    {
        $abilities = $this->getAttribute('abilities');

        if ($abilities === null) {
            return false;
        }

        if (in_array('*', $abilities, true)) {
            return true;
        }

        return in_array($ability, $abilities, true);
    }

    public function cant($ability): bool
    {
        return ! $this->can($ability);
    }

    public static function findToken($token): ?static
    {
        if ($token === null || $token === '') {
            return null;
        }

        // Format is id|plain, from HasApiTokens::createToken().
        if (str_contains($token, '|')) {
            [$id, $plain] = explode('|', $token, 2);

            if (! is_numeric($id) || $plain === '') {
                return null;
            }

            $found = static::where(['id' => (int) $id])->first();

            if (! $found) {
                return null;
            }

            if (! hash_equals($found['token'], hash('sha256', $plain))) {
                return null;
            }

            return $found;
        }

        // Plain alone, lookup by token hash via secondary index.
        $hash = hash('sha256', $token);

        return static::where(['token' => $hash])->first();
    }

    // Returns the owner Model, not a MorphTo Relation, to avoid SQL.
    // Kept as a method for $token->tokenable() in package tests.
    public function tokenable(): mixed
    {
        $type = $this->getAttribute('tokenable_type');
        $id = $this->getAttribute('tokenable_id');

        if (! $type || $id === null || $id === '') {
            return null;
        }

        if (! class_exists($type)) {
            return null;
        }

        $instance = new $type();
        $key = method_exists($instance, 'getKeyName') ? $instance->getKeyName() : 'id';

        return $type::where([$key => (int) $id])->first();
    }

    // This is the fix for $token->tokenable as a property.
    // Eloquent would call getRelationshipFromMethod() and throw
    // "must return a relationship instance" because tokenable()
    // returns a Model, not a Relation. Intercept it here.
    public function getRelationValue($key)
    {
        if ($key === 'tokenable') {
            if ($this->relationLoaded('tokenable')) {
                return $this->relations['tokenable'];
            }

            $owner = $this->tokenable();

            $this->setRelation('tokenable', $owner);

            return $owner;
        }

        return parent::getRelationValue($key);
    }
}