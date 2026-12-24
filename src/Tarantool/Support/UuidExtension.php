<?php

namespace Tarantool\Nosql\Support;

use InvalidArgumentException;
use MessagePack\BufferUnpacker;
use MessagePack\Extension;
use MessagePack\Packer;

/**
 * Packs Support\Uuid as Tarantool native uuid: MsgPack ext type 2,
 * 16 byte payload. Unpacks ext type 2 back into Support\Uuid.
 */
final class UuidExtension implements Extension
{
    private const TYPE = 2;

    public function getType(): int
    {
        return self::TYPE;
    }

    public function pack(Packer $packer, mixed $value): ?string
    {
        if (! $value instanceof Uuid) {
            return null;
        }

        return $packer->packExt(self::TYPE, $value->toBinary());
    }

    public function unpackExt(BufferUnpacker $unpacker, int $extLength): Uuid
    {
        if ($extLength !== 16) {
            throw new InvalidArgumentException(
                "Tarantool uuid payload must be 16 bytes, got {$extLength}."
            );
        }

        return Uuid::fromBinary($unpacker->read($extLength));
    }
}