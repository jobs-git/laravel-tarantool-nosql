<?php

namespace Tarantool\Nosql\Schema;

use Closure;
use Illuminate\Database\Schema\Builder as BaseBuilder;

class Builder extends BaseBuilder
{
    protected function createBlueprint($table, ?Closure $callback = null)
    {
        return new Blueprint($this->connection, $table, $callback);
    }

    public function create($table, Closure $callback)
    {
        $blueprint = $this->createBlueprint($table, $callback);

        $blueprint->executeCreation();
    }

    public function table($table, Closure $callback)
    {
        $blueprint = $this->createBlueprint($table, $callback);

        $blueprint->executeAlteration();
    }

    protected function prefixedTable($table): string
    {
        $database = $this->connection->getConfig('database') ?? '';

        if ($database && ! str_starts_with($table, $database . '_')) {
            return $database . '_' . $table;
        }

        return $table;
    }

    public function drop($table)
    {
        $space = $this->prefixedTable($table);
        $safe = str_replace("'", "\\'", $space);

        $this->connection->evaluateInternal("
            if box.space['{$safe}'] ~= nil then
                box.space['{$safe}']:drop()
            end
        ");
    }

    public function dropIfExists($table)
    {
        $this->drop($table);
    }

    public function hasTable($table)
    {
        $space = $this->prefixedTable($table);
        $safe = str_replace("'", "\\'", $space);

        $result = $this->connection->evaluateInternal("
            return box.space['{$safe}'] ~= nil
        ");

        if (is_array($result)) {
            return (bool) ($result[0] ?? false);
        }

        return (bool) $result;
    }

    public function hasColumn($table, $column)
    {
        $space = $this->prefixedTable($table);
        $safeTable = str_replace("'", "\\'", $space);
        $safeCol = str_replace("'", "\\'", $column);

        $result = $this->connection->evaluateInternal("
            local s = box.space['{$safeTable}']
            if s == nil then return false end
            for _, f in ipairs(s:format()) do
                if f.name == '{$safeCol}' then return true end
            end
            return false
        ");

        if (is_array($result)) {
            return (bool) ($result[0] ?? false);
        }

        return (bool) $result;
    }
    public function dropAllTables(): void
    {
        $this->connection->evaluateInternal(<<<'LUA'
            local prefix = ...

            local function inScope(name)
                if type(name) ~= 'string' then
                    return false
                end
                if prefix == '' then
                    return name:sub(1, 1) ~= '_'
                end
                return name:sub(1, #prefix) == prefix
            end

            local names = {}
            for _, tuple in box.space._space:pairs() do
                local name = tuple[3]
                if inScope(name) then
                    table.insert(names, name)
                end
            end

            for _, name in ipairs(names) do
                if box.space[name] then
                    box.space[name]:drop()
                end
            end

            local sequences = {}
            for _, tuple in box.space._sequence:pairs() do
                local name = tuple[3]
                if inScope(name) then
                    table.insert(sequences, name)
                end
            end

            for _, name in ipairs(sequences) do
                if box.sequence[name] then
                    box.sequence[name]:drop()
                end
            end
        LUA, [$this->connection->spacePrefix()]);
    }

    public function dropAllViews(): void
    {
    }

    public function dropAllTypes(): void
    {
    }
}