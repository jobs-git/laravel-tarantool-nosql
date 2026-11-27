<?php

declare(strict_types=1);

namespace Tarantool\Nosql\Queue;

use DateTimeImmutable;
use Illuminate\Queue\Failed\FailedJobProviderInterface;
use Tarantool\Nosql\Support\ModelResolver;

class DatabaseFailedJobProvider implements FailedJobProviderInterface
{
    public function __construct(
        protected ModelResolver $resolver,
        protected string $table = 'failed_jobs'
    ) {
    }

    public function log($connection, $queue, $payload, $exception)
    {
        $modelClass = $this->resolver->resolve($this->table);

        if ($modelClass === null) {
            throw new \RuntimeException(
                "No Tarantool Model found for the '{$this->table}' table."
            );
        }

        $uuid = (string) \Illuminate\Support\Str::uuid();

        return $modelClass::query()->insertGetId([
            'uuid' => $uuid,
            'connection' => $connection,
            'queue' => $queue,
            'payload' => $payload,
            'exception' => $this->exceptionToString($exception),
            'failed_at' => new DateTimeImmutable(),
        ]);
    }

    public function all()
    {
        $modelClass = $this->resolver->resolve($this->table);

        if ($modelClass === null) {
            return [];
        }

        return $modelClass::query()->orderBy('failed_at')->get()->map(fn ($row) => (object) [
            'id' => $row['uuid'],
            'connection' => $row['connection'],
            'queue' => $row['queue'],
            'payload' => $row['payload'],
            'exception' => $row['exception'],
            'failed_at' => $row['failed_at'],
        ])->all();
    }

    public function find($id)
    {
        $modelClass = $this->resolver->resolve($this->table);

        if ($modelClass === null) {
            return null;
        }

        $row = $modelClass::where(['uuid' => $id])->first();

        if ($row === null) {
            return null;
        }

        return (object) [
            'id' => $row['uuid'],
            'connection' => $row['connection'],
            'queue' => $row['queue'],
            'payload' => $row['payload'],
            'exception' => $row['exception'],
            'failed_at' => $row['failed_at'],
        ];
    }

    public function forget($id)
    {
        $modelClass = $this->resolver->resolve($this->table);

        if ($modelClass === null) {
            return false;
        }

        return $modelClass::where(['uuid' => $id])->delete() > 0;
    }

    public function flush($hours = null)
    {
        $modelClass = $this->resolver->resolve($this->table);

        if ($modelClass === null) {
            return;
        }

        if ($hours === null) {
            $modelClass::query()->delete();
            return;
        }

        // No Lua hack, no hardcoded space, no string compare.
        // failed_at is datetime, so compare as datetime in PHP.
        $cutoff = (new DateTimeImmutable())->modify("-{$hours} hours");
        $rows = $modelClass::query()->get();

        foreach ($rows as $row) {
            $failedAt = $row['failed_at'] ?? null;

            if ($failedAt === null) {
                continue;
            }

            $failedAtDt = $failedAt instanceof \DateTimeInterface
                ? $failedAt
                : new DateTimeImmutable((string) $failedAt);

            if ($failedAtDt <= $cutoff) {
                $this->forget($row['uuid']);
            }
        }
    }

    public function count($queue = null)
    {
        $modelClass = $this->resolver->resolve($this->table);

        if ($modelClass === null) {
            return 0;
        }

        $rows = $modelClass::query()->get();

        if ($queue === null) {
            return count($rows);
        }

        return count(array_filter($rows, fn ($row) => ($row['queue'] ?? null) === $queue));
    }

    public function ids($queue = null)
    {
        $modelClass = $this->resolver->resolve($this->table);

        if ($modelClass === null) {
            return [];
        }

        $rows = $modelClass::query()->get();

        if ($queue !== null) {
            $rows = array_filter($rows, fn ($row) => ($row['queue'] ?? null) === $queue);
        }

        return array_values(array_map(fn ($row) => $row['uuid'], $rows));
    }

    protected function exceptionToString($exception): string
    {
        if ($exception instanceof \Throwable) {
            return $exception->getMessage();
        }

        return (string) $exception;
    }
}