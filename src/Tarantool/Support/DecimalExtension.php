<?php

namespace Tarantool\Nosql\Support;

use MessagePack\BufferUnpacker;
use MessagePack\Extension;
use MessagePack\Packer;

final class DecimalExtension implements Extension
{
    private const MP_DECIMAL = 1;

    public function getType(): int
    {
        return self::MP_DECIMAL;
    }

    public function pack(Packer $packer, mixed $value): ?string
    {
        if (! $value instanceof Decimal) {
            return null;
        }

        $digits = $value->getDigits();
        $scale = $value->getScale();

        $nibbles = [];
        if ((strlen($digits) + 1) % 2 === 1) {
            $nibbles[] = 0;
        }
        foreach (str_split($digits) as $ch) {
            $nibbles[] = (int) $ch;
        }
        $nibbles[] = $value->isNegative() ? 0x0D : 0x0C;

        $bcd = '';
        for ($i = 0; $i < count($nibbles); $i += 2) {
            $bcd .= chr(($nibbles[$i] << 4) | $nibbles[$i + 1]);
        }

        $payload = $packer->pack($scale) . $bcd;

        return $packer->packExt(self::MP_DECIMAL, $payload);
    }

    public function unpackExt(BufferUnpacker $unpacker, int $extLength): mixed
    {
        $data = $unpacker->read($extLength);
        [$scale, $offset] = $this->parseScale($data);

        $bcd = substr($data, $offset);
        if ($bcd === '' || $bcd === false) {
            throw new \RuntimeException('Invalid Tarantool decimal: missing BCD bytes');
        }

        $digitNibbles = [];
        $signNibble = 0x0C;
        $len = strlen($bcd);
        for ($i = 0; $i < $len; $i++) {
            $byte = ord($bcd[$i]);
            $hi = $byte >> 4;
            $lo = $byte & 0x0F;
            if ($i === $len - 1) {
                $digitNibbles[] = $hi;
                $signNibble = $lo;
            } else {
                $digitNibbles[] = $hi;
                $digitNibbles[] = $lo;
            }
        }

        if (! in_array($signNibble, [0x0A, 0x0B, 0x0C, 0x0D, 0x0E, 0x0F], true)) {
            throw new \RuntimeException(sprintf('Invalid Tarantool decimal sign nibble: 0x%02x', $signNibble));
        }
        $negative = in_array($signNibble, [0x0B, 0x0D], true);

        $digits = ltrim(implode('', $digitNibbles), '0');
        if ($digits === '') {
            $digits = '0';
            $negative = false;
        }

        if ($scale >= 0) {
            if ($scale === 0) {
                $str = $digits;
            } elseif (strlen($digits) > $scale) {
                $str = substr($digits, 0, strlen($digits) - $scale) . '.' . substr($digits, strlen($digits) - $scale);
            } else {
                $str = '0.' . str_pad($digits, $scale, '0', STR_PAD_LEFT);
            }
        } else {
            $str = $digits . str_repeat('0', -$scale);
        }

        if ($negative && $digits !== '0') {
            $str = '-' . $str;
        }

        return new Decimal($str);
    }

    private function parseScale(string $data): array
    {
        if ($data === '') {
            throw new \RuntimeException('Invalid Tarantool decimal: missing scale');
        }

        $b0 = ord($data[0]);

        if ($b0 <= 0x7F) {
            return [$b0, 1];
        }
        if ($b0 >= 0xE0) {
            return [$b0 - 256, 1];
        }

        return match ($b0) {
            0xCC => [ord($data[1]), 2],
            0xCD => [unpack('n', substr($data, 1, 2))[1], 3],
            0xCE => [unpack('N', substr($data, 1, 4))[1], 5],
            0xCF => [(int) unpack('J', substr($data, 1, 8))[1], 9],
            0xD0 => [unpack('c', substr($data, 1, 1))[1], 2],
            0xD1 => [unpack('n', substr($data, 1, 2))[1] >= 32768 ? unpack('n', substr($data, 1, 2))[1] - 65536 : unpack('n', substr($data, 1, 2))[1], 3],
            0xD2 => [unpack('N', substr($data, 1, 4))[1] >= 2147483648 ? unpack('N', substr($data, 1, 4))[1] - 4294967296 : unpack('N', substr($data, 1, 4))[1], 5],
            default => throw new \RuntimeException(sprintf('Invalid Tarantool decimal scale byte: 0x%02x', $b0)),
        };
    }
}