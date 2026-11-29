<?php

namespace Tarantool\Nosql\Concerns;

trait ChecksLevel
{
    protected function currentLevel(): string
    {
        $raw = $_ENV['DB_CONNECTION_LEVEL']
            ?? $_SERVER['DB_CONNECTION_LEVEL']
            ?? (getenv('DB_CONNECTION_LEVEL') !== false ? getenv('DB_CONNECTION_LEVEL') : null);

        if ($raw === null) {
            try {
                $raw = function_exists('config') ? config('tarantool.connection_level') : null;
            } catch (\Throwable $e) {
                $raw = null;
            }
        }

        $level = strtolower(trim((string) ($raw ?? 'basic')));

        return in_array($level, ['basic', 'full'], true) ? $level : 'basic';
    }

    protected function levelAtLeast(string $needed): bool
    {
        $levels = ['basic' => 1, 'full' => 2];

        return $levels[$this->currentLevel()] >= ($levels[$needed] ?? PHP_INT_MAX);
    }

    protected function ensureLevel(string $needed): void
    {
        if (! $this->levelAtLeast($needed)) {
            throw new \RuntimeException(
                "Blocked: this operation needs DB_CONNECTION_LEVEL={$needed}, current is {$this->currentLevel()}"
            );
        }
    }
}