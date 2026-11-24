<?php

namespace Tarantool\Nosql\Support;

use JsonSerializable;
use Stringable;

final class Decimal implements JsonSerializable, Stringable
{
    private string $value;
    private string $digits;
    private int $scale;
    private bool $negative;

    public function __construct(string|int|float|self $value)
    {
        if ($value instanceof self) {
            $this->value = $value->value;
            $this->digits = $value->digits;
            $this->scale = $value->scale;
            $this->negative = $value->negative;
            return;
        }

        $raw = trim((string) $value);

        if ($raw === '' || ! preg_match('/^[+-]?(\d+(\.\d*)?|\.\d+)([eE][+-]?\d+)?$/', $raw)) {
            throw new \InvalidArgumentException("Invalid decimal value: {$raw}");
        }

        $negative = str_starts_with($raw, '-');
        $raw = ltrim($raw, '+-');

        $exponent = 0;
        if (str_contains($raw, 'e') || str_contains($raw, 'E')) {
            [$mantissa, $exp] = preg_split('/[eE]/', $raw);
            $raw = $mantissa;
            $exponent = (int) $exp;
        }

        if (str_contains($raw, '.')) {
            [$intPart, $fracPart] = explode('.', $raw, 2);
            $digits = $intPart . $fracPart;
            $scale = strlen($fracPart) - $exponent;
        } else {
            $digits = $raw;
            $scale = 0 - $exponent;
        }

        if ($scale < 0) {
            $digits .= str_repeat('0', -$scale);
            $scale = 0;
        }

        $digits = ltrim($digits, '0');
        if ($digits === '') {
            $digits = '0';
            $negative = false;
        }

        $this->digits = $digits;
        $this->scale = $scale;
        $this->negative = $negative && $digits !== '0';

        if ($scale === 0) {
            $this->value = ($this->negative ? '-' : '') . $digits;
        } elseif (strlen($digits) > $scale) {
            $int = substr($digits, 0, strlen($digits) - $scale);
            $frac = substr($digits, strlen($digits) - $scale);
            $this->value = ($this->negative ? '-' : '') . $int . '.' . $frac;
        } else {
            $frac = str_pad($digits, $scale, '0', STR_PAD_LEFT);
            $this->value = ($this->negative ? '-' : '') . '0.' . $frac;
        }
    }

    public function __toString(): string
    {
        return $this->value;
    }

    public function toString(): string
    {
        return $this->value;
    }

    public function getDigits(): string
    {
        return $this->digits;
    }

    public function getScale(): int
    {
        return $this->scale;
    }

    public function isNegative(): bool
    {
        return $this->negative;
    }

    public function toScale(int $scale): string
    {
        if ($this->scale === $scale) {
            return $this->value;
        }
        if ($this->scale < $scale) {
            if ($this->scale === 0) {
                return $this->value . '.' . str_repeat('0', $scale);
            }
            return $this->value . str_repeat('0', $scale - $this->scale);
        }
        if (function_exists('bcadd')) {
            $half = '0.' . str_repeat('0', $scale) . '5';
            $adjusted = $this->negative
                ? bcsub($this->value, $half, $scale + 1)
                : bcadd($this->value, $half, $scale + 1);
            $rounded = bcadd($adjusted, '0', $scale);
            if (ltrim($rounded, '-0.') === '') {
                $rounded = '0.' . str_repeat('0', $scale);
            }
            return $rounded;
        }
        return number_format((float) $this->value, $scale, '.', '');
    }

    public function jsonSerialize(): string
    {
        return $this->value;
    }
}