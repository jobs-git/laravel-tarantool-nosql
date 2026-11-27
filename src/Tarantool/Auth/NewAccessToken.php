<?php

declare(strict_types=1);

namespace Tarantool\Nosql\Auth;

class NewAccessToken
{
    public mixed $accessToken;

    public string $plainTextToken;

    public function __construct(mixed $accessToken, string $plainTextToken)
    {
        $this->accessToken = $accessToken;
        $this->plainTextToken = $plainTextToken;
    }

    public function toArray(): array
    {
        return [
            'access_token' => $this->accessToken,
            'token_type' => 'Bearer',
            'plain_text_token' => $this->plainTextToken,
        ];
    }
}