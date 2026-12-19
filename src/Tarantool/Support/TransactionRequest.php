<?php

namespace Tarantool\Nosql\Support;

use Tarantool\Client\Request\Request;

/**
 * IPROTO_BEGIN, IPROTO_COMMIT, and IPROTO_ROLLBACK requests.
 * The stream id itself is added by StreamPacker.
 */
final class TransactionRequest implements Request
{
    public const BEGIN = 0x0e;
    public const COMMIT = 0x0f;
    public const ROLLBACK = 0x10;

    private const KEY_TIMEOUT = 0x56;

    private function __construct(private int $type, private array $body = [])
    {
    }

    public static function begin(float $timeout = 30.0): self
    {
        return new self(self::BEGIN, [self::KEY_TIMEOUT => $timeout]);
    }

    public static function commit(): self
    {
        return new self(self::COMMIT);
    }

    public static function rollBack(): self
    {
        return new self(self::ROLLBACK);
    }

    public function getType(): int
    {
        return $this->type;
    }

    public function getBody(): array
    {
        return $this->body;
    }
}