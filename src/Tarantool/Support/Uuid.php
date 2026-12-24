<?php

namespace Tarantool\Nosql\Support;

use InvalidArgumentException;
use JsonSerializable;
use Stringable;

/**
 * Native Tarantool uuid value.
 *
 * Constructed from the canonical string form, stored as 16 bytes,
 * stringifies back to canonical lowercase form. Builder converts
 * string -> Uuid on write and Uuid -> string on read, so callers
 * only ever handle strings.
 */
final class Uuid implements Stringable, JsonSerializable
{
    private string $binary;

    public function __construct(string $uuid)
    {
        $uuid = trim($uuid);

        if (! self::isValid($uuid)) {
            throw new InvalidArgumentException("Invalid uuid [{$uuid}].");
        }

        $this->binary = hex2bin(str_replace('-', '', $uuid));
    }

    public static function isValid(string $uuid): bool
    {
        return preg_match(
            '/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/',
            trim($uuid)
        ) === 1;
    }

    public static function fromBinary(string $binary): self
    {
        if (strlen($binary) !== 16) {
            throw new InvalidArgumentException(
                'Uuid binary must be 16 bytes, got ' . strlen($binary) . '.'
            );
        }

        $hex = bin2hex($binary);

        return new self(sprintf(
            '%s-%s-%s-%s-%s',
            substr($hex, 0, 8),
            substr($hex, 8, 4),
            substr($hex, 12, 4),
            substr($hex, 16, 4),
            substr($hex, 20, 12)
        ));
    }

    public function toBinary(): string
    {
        return $this->binary;
    }

    public function equals(self $other): bool
    {
        return hash_equals($this->binary, $other->binary);
    }

    public function __toString(): string
    {
        $hex = bin2hex($this->binary);

        return sprintf(
            '%s-%s-%s-%s-%s',
            substr($hex, 0, 8),
            substr($hex, 8, 4),
            substr($hex, 12, 4),
            substr($hex, 16, 4),
            substr($hex, 20, 12)
        );
    }

    public function jsonSerialize(): string
    {
        return (string) $this;
    }
}