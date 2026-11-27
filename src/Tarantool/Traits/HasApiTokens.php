<?php

declare(strict_types=1);

namespace Tarantool\Nosql\Traits;

use Illuminate\Support\Str;
use Tarantool\Nosql\Auth\NewAccessToken;
use Tarantool\Nosql\Eloquent\Model;
use Tarantool\Nosql\Models\PersonalAccessToken;

trait HasApiTokens
{
    protected $accessToken;

    public function tokens()
    {
        return $this->hasMany(PersonalAccessToken::class, 'tokenable_id', 'id');
    }

    public function createToken(string $name, array $abilities = ['*'], $expiresAt = null): NewAccessToken
    {
        $plain = Str::random(40);

        $token = PersonalAccessToken::create([
            'tokenable_type' => static::class,
            'tokenable_id' => $this->getAttribute($this->getKeyName()),
            'name' => $name,
            'token' => hash('sha256', $plain),
            'abilities' => $abilities,
            'expires_at' => $expiresAt,
        ]);

        $id = $token instanceof Model
            ? $token->getAttribute('id')
            : $token['id'];

        return new NewAccessToken($token, $id . '|' . $plain);
    }

    public function currentAccessToken(): mixed
    {
        return $this->accessToken;
    }

    public function withAccessToken($token): static
    {
        $this->accessToken = $token;

        return $this;
    }

    public function tokenCan($ability): bool
    {
        $token = $this->currentAccessToken();

        if ($token === null) {
            return false;
        }

        return $token->can($ability);
    }
}