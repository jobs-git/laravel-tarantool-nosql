<?php

namespace Tarantool\Nosql;

use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Contracts\Support\Jsonable;

/** @internal - return type only, not for direct construction */
final class ReadOnlyRecord extends \ArrayObject implements Arrayable, Jsonable, \JsonSerializable
{
    public function __construct(array $input = [])
    {
        parent::__construct($input, \ArrayObject::ARRAY_AS_PROPS);
    }

    public static function fromArray(array $input): self
    {
        return new self($input);
    }

    public function toArray(): array
    {
        $out = [];
        foreach ($this->getArrayCopy() as $key => $value) {
            $out[$key] = $this->convertValue($value);
        }
        return $out;
    }

    public function toJson($options = 0): string
    {
        return (string) json_encode($this->toArray(), $options);
    }

    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    protected function convertValue(mixed $value): mixed
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d H:i:s');
        }
        if ($value instanceof \Tarantool\Nosql\Support\Decimal) {
            return (string) $value;
        }
        if (is_object($value) && str_contains(strtolower(get_class($value)), 'decimal')) {
            return (string) $value;
        }
        if ($value instanceof self) {
            return $value->toArray();
        }
        if (is_array($value)) {
            $out = [];
            foreach ($value as $k => $v) {
                $out[$k] = $this->convertValue($v);
            }
            return $out;
        }
        return $value;
    }

    public function offsetSet(mixed $key, mixed $value): void
    {
        throw new \RuntimeException(
            "Tarantool strict standard enforced: Returned records are read-only. " .
            "Cannot mutate '{$key}' directly; use Model::where(['id' => \$id])->update([...])."
        );
    }

    public function offsetUnset(mixed $key): void
    {
        throw new \RuntimeException(
            "Tarantool strict standard enforced: Returned records are read-only. Cannot unset '{$key}'."
        );
    }

    public function __set($key, $value): void
    {
        throw new \RuntimeException(
            "Tarantool strict standard enforced: Returned records are read-only. " .
            "Cannot mutate '{$key}' directly; use Model::where(['id' => \$id])->update([...])."
        );
    }

    public function __unset($key): void
    {
        throw new \RuntimeException(
            "Tarantool strict standard enforced: Returned records are read-only. Cannot unset '{$key}'."
        );
    }
}