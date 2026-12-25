<?php

namespace Tarantool\Nosql\Schema;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint as BaseBlueprint;
use Illuminate\Support\Fluent;

class Blueprint extends BaseBlueprint
{
    public $engine = 'memtx';
    protected $spaceName;
    protected $tarantoolColumns = [];
    protected $tarantoolIndexes = [];
    protected $primaryKey = 'id';
    protected $lastColumn = null;
    protected $primaryKeyDefined = false;
    protected $autoIncrement = false;

    public function __construct(Connection $connection, $table, ?Closure $callback = null)
    {
        $this->spaceName = $this->prefixedTable($connection, $table);
        $this->engine = 'memtx';
        $this->tarantoolColumns = [];
        $this->tarantoolIndexes = [];
        $this->primaryKey = 'id';
        $this->lastColumn = null;
        $this->primaryKeyDefined = false;
        $this->autoIncrement = false;

        parent::__construct($connection, $table, $callback);

        $this->table = $this->spaceName;
        $this->spaceName = $this->table;
    }

    protected function prefixedTable(Connection $connection, $table): string
    {
        $database = null;

        try {
            $database = $connection->getConfig('database') ?? null;
        } catch (\Throwable $e) {
            $database = null;
        }

        if (! $database) {
            try {
                $database = config('database.connections.tarantool.database', '');
            } catch (\Throwable $e) {
                $database = '';
            }
        }

        if ($database && ! str_starts_with($table, $database . '_')) {
            return $database . '_' . $table;
        }

        return $table;
    }

    public function getSpaceName(): string
    {
        return $this->spaceName;
    }

    protected function syncFromFluent(): void
    {
        foreach ($this->columns as $fluent) {
            if (! $fluent instanceof Fluent) {
                continue;
            }

            $name = $fluent->get('name');

            $idx = null;
            foreach ($this->tarantoolColumns as $i => $col) {
                if ($col['name'] === $name) {
                    $idx = $i;
                    break;
                }
            }

            if ($idx === null) {
                continue;
            }

            if ($fluent->get('nullable')) {
                $this->tarantoolColumns[$idx]['is_nullable'] = true;
            }

            if ($fluent->get('default') !== null) {
                $this->tarantoolColumns[$idx]['default'] = $fluent->get('default');
            }

            if ($fluent->get('autoIncrement') || $fluent->get('auto_increment')) {
                $this->autoIncrement = true;
            }

            if ($fluent->get('primary')) {
                $this->primaryKey = $name;
                $this->primaryKeyDefined = true;
            }

            if ($fluent->get('index')) {
                $exists = false;
                foreach ($this->tarantoolIndexes as $ex) {
                    if ($ex['name'] === $name && $ex['fields'] === [$name] && ! $ex['unique']) {
                        $exists = true;
                    }
                }
                if (! $exists) {
                    $this->tarantoolIndexes[] = [
                        'name' => $name,
                        'fields' => [$name],
                        'unique' => false,
                    ];
                }
            }

            if ($fluent->get('unique')) {
                $exists = false;
                foreach ($this->tarantoolIndexes as $ex) {
                    if ($ex['name'] === $name && $ex['fields'] === [$name] && $ex['unique']) {
                        $exists = true;
                    }
                }
                if (! $exists) {
                    $this->tarantoolIndexes[] = [
                        'name' => $name,
                        'fields' => [$name],
                        'unique' => true,
                    ];
                }
            }
        }
    }

    protected function addTarantoolColumn(string $tarantoolType, $column, array $attributes = []): Fluent
    {
        $this->tarantoolColumns[] = [
            'name' => $column,
            'type' => $tarantoolType,
            'is_nullable' => false,
            'default' => $attributes['default'] ?? null,
        ];
        $this->lastColumn = array_key_last($this->tarantoolColumns);

        return $this->addColumn($tarantoolType, $column, $attributes);
    }

    protected function getLastColumnName()
    {
        if ($this->lastColumn !== null && isset($this->tarantoolColumns[$this->lastColumn])) {
            return $this->tarantoolColumns[$this->lastColumn]['name'];
        }
        return null;
    }

    public function autoIncrement(): self
    {
        $this->autoIncrement = true;
        return $this;
    }

    public function id($column = 'id'): Fluent
    {
        if ($this->primaryKeyDefined) {
            throw new \LogicException("A primary key has already been defined for this space.");
        }
        $this->primaryKey = $column;
        $this->primaryKeyDefined = true;
        $this->autoIncrement = true;

        return $this->addTarantoolColumn('unsigned', $column);
    }

    public function uuid($column = 'id'): Fluent
    {
        return $this->addTarantoolColumn('uuid', $column);
    }

    public function ulid($column = 'ulid', $length = 26): Fluent
    {
        return $this->addTarantoolColumn('string', $column, compact('length'));
    }

    public function increments($column): Fluent
    {
        $this->autoIncrement = true;
        return $this->addTarantoolColumn('unsigned', $column);
    }

    public function bigIncrements($column): Fluent
    {
        $this->autoIncrement = true;
        return $this->addTarantoolColumn('unsigned', $column);
    }

    public function smallIncrements($column): Fluent
    {
        $this->autoIncrement = true;
        return $this->addTarantoolColumn('unsigned', $column);
    }

    public function tinyIncrements($column): Fluent
    {
        $this->autoIncrement = true;
        return $this->addTarantoolColumn('unsigned', $column);
    }

    public function mediumIncrements($column): Fluent
    {
        $this->autoIncrement = true;
        return $this->addTarantoolColumn('unsigned', $column);
    }

    public function tinyInteger($column, $autoIncrement = false, $unsigned = false): Fluent
    {
        return $this->integer($column, $autoIncrement, $unsigned);
    }

    public function smallInteger($column, $autoIncrement = false, $unsigned = false): Fluent
    {
        return $this->integer($column, $autoIncrement, $unsigned);
    }

    public function mediumInteger($column, $autoIncrement = false, $unsigned = false): Fluent
    {
        return $this->integer($column, $autoIncrement, $unsigned);
    }

    public function integer($column, $autoIncrement = false, $unsigned = false): Fluent
    {
        $type = $unsigned ? 'unsigned' : 'integer';
        $fluent = $this->addTarantoolColumn($type, $column);
        if ($autoIncrement) {
            $this->autoIncrement = true;
        }
        return $fluent;
    }

    public function unsignedInteger($column, $autoIncrement = false): Fluent
    {
        $fluent = $this->addTarantoolColumn('unsigned', $column);
        if ($autoIncrement) {
            $this->autoIncrement = true;
        }
        return $fluent;
    }

    public function unsignedTinyInteger($column, $autoIncrement = false): Fluent
    {
        return $this->unsignedInteger($column, $autoIncrement);
    }

    public function unsignedSmallInteger($column, $autoIncrement = false): Fluent
    {
        return $this->unsignedInteger($column, $autoIncrement);
    }

    public function unsignedMediumInteger($column, $autoIncrement = false): Fluent
    {
        return $this->unsignedInteger($column, $autoIncrement);
    }

    public function bigInteger($column, $autoIncrement = false, $unsigned = false): Fluent
    {
        return $this->integer($column, $autoIncrement, $unsigned);
    }

    public function unsignedBigInteger($column, $autoIncrement = false): Fluent
    {
        return $this->unsignedInteger($column, $autoIncrement);
    }

    public function unsigned($column): Fluent
    {
        return $this->unsignedInteger($column);
    }

    public function decimal($column, $total = 8, $places = 2, $unsigned = false): Fluent
    {
        return $this->addTarantoolColumn('decimal', $column, compact('total', 'places', 'unsigned'));
    }

    public function float($column, $total = 8, $places = 2, $unsigned = false): Fluent
    {
        return $this->addTarantoolColumn('double', $column, compact('total', 'places', 'unsigned'));
    }

    public function double($column, $total = null, $places = null, $unsigned = false): Fluent
    {
        return $this->addTarantoolColumn('double', $column, compact('total', 'places', 'unsigned'));
    }

    public function string($column, $length = null): Fluent
    {
        return $this->addTarantoolColumn('string', $column, compact('length'));
    }

    public function char($column, $length = null): Fluent
    {
        return $this->string($column, $length);
    }

    public function text($column): Fluent
    {
        return $this->string($column);
    }

    public function mediumText($column): Fluent
    {
        return $this->string($column);
    }

    public function longText($column): Fluent
    {
        return $this->string($column);
    }

    public function json($column): Fluent
    {
        return $this->addTarantoolColumn('map', $column);
    }

    public function jsonb($column): Fluent
    {
        return $this->addTarantoolColumn('map', $column);
    }

    public function map($column): Fluent
    {
        return $this->addTarantoolColumn('map', $column);
    }

    public function array($column): Fluent
    {
        return $this->addTarantoolColumn('array', $column);
    }

    public function scalar($column): Fluent
    {
        return $this->addTarantoolColumn('scalar', $column);
    }

    public function boolean($column): Fluent
    {
        return $this->addTarantoolColumn('boolean', $column);
    }

    public function binary($column, $length = null, $fixed = false): Fluent
    {
        return $this->addTarantoolColumn('varbinary', $column, compact('length', 'fixed'));
    }

    public function ipAddress($column = 'ip_address'): Fluent
    {
        return $this->addTarantoolColumn('string', $column);
    }

    public function macAddress($column = 'mac_address'): Fluent
    {
        return $this->addTarantoolColumn('string', $column);
    }

    public function date($column): Fluent
    {
        return $this->addTarantoolColumn('datetime', $column);
    }

    public function dateTime($column, $precision = null): Fluent
    {
        return $this->addTarantoolColumn('datetime', $column, compact('precision'));
    }

    public function dateTimeTz($column, $precision = null): Fluent
    {
        return $this->addTarantoolColumn('datetime', $column, compact('precision'));
    }

    public function time($column, $precision = null): Fluent
    {
        return $this->addTarantoolColumn('string', $column, compact('precision'));
    }

    public function timeTz($column, $precision = null): Fluent
    {
        return $this->addTarantoolColumn('string', $column, compact('precision'));
    }

    public function timestamp($column, $precision = null): Fluent
    {
        $fluent = $this->addTarantoolColumn('datetime', $column, compact('precision'));
        $this->tarantoolColumns[$this->lastColumn]['is_nullable'] = true;
        $fluent->nullable();
        return $fluent;
    }

    public function timestampTz($column, $precision = null): Fluent
    {
        return $this->timestamp($column, $precision);
    }

    public function timestamps($precision = null): void
    {
        $this->timestamp('created_at', $precision);
        $this->timestamp('updated_at', $precision);
    }

    public function timestampsTz($precision = null): void
    {
        $this->timestamp('created_at', $precision);
        $this->timestamp('updated_at', $precision);
    }

    public function year($column): Fluent
    {
        return $this->addTarantoolColumn('integer', $column);
    }

    public function enum($column, array $allowed): Fluent
    {
        return $this->addTarantoolColumn('string', $column, compact('allowed'));
    }

    public function softDeletes($column = 'deleted_at', $precision = null): void
    {
        $this->timestamp($column, $precision);
    }

    public function softDeletesTz($column = 'deleted_at', $precision = null): void
    {
        $this->timestamp($column, $precision);
    }

    public function tarantoolNumber($column): Fluent
    {
        return $this->addTarantoolColumn('number', $column);
    }

    public function nullable(): self
    {
        if ($this->lastColumn !== null && isset($this->tarantoolColumns[$this->lastColumn])) {
            $this->tarantoolColumns[$this->lastColumn]['is_nullable'] = true;
            $lastFluent = end($this->columns);
            if ($lastFluent instanceof Fluent) {
                $lastFluent->nullable = true;
            }
        }
        return $this;
    }

    public function default($value): self
    {
        if ($this->lastColumn !== null && isset($this->tarantoolColumns[$this->lastColumn])) {
            $this->tarantoolColumns[$this->lastColumn]['default'] = $value;
            $lastFluent = end($this->columns);
            if ($lastFluent instanceof Fluent) {
                $lastFluent->default = $value;
            }
        }
        return $this;
    }

    public function unique($columns = null, $name = null, $algorithm = null): Fluent
    {
        if ($columns === null) {
            $columns = $this->getLastColumnName();
        }
        $fluent = parent::unique($columns, $name, $algorithm);

        $cols = is_array($columns) ? $columns : [$columns];
        $this->tarantoolIndexes[] = [
            'name' => $name ?? implode('_', $cols),
            'fields' => $cols,
            'unique' => true,
        ];

        return $fluent;
    }

    public function index($columns = null, $name = null, $algorithm = null): Fluent
    {
        if (is_bool($columns)) {
            $unique = $columns;
            $columns = $this->getLastColumnName();
            if ($unique) {
                return $this->unique($columns, $name, $algorithm);
            }
        }

        if ($columns === null) {
            $columns = $this->getLastColumnName();
        }

        $fluent = parent::index($columns, $name, $algorithm);

        $cols = is_array($columns) ? $columns : [$columns];
        $this->tarantoolIndexes[] = [
            'name' => $name ?? implode('_', $cols),
            'fields' => $cols,
            'unique' => false,
        ];

        return $fluent;
    }

    public function primary($columns = null, $name = null, $algorithm = null): Fluent
    {
        if ($columns === null) {
            $columns = $this->getLastColumnName();
        }

        if ($this->primaryKeyDefined && $columns !== $this->primaryKey) {
            throw new \LogicException("A primary key has already been defined for this space.");
        }

        $this->primaryKey = $columns;
        $this->primaryKeyDefined = true;

        return parent::primary($columns, $name, $algorithm);
    }

    public function executeCreation(): void
    {
        $this->syncFromFluent();

        $hasIdColumn = false;
        foreach ($this->tarantoolColumns as $col) {
            if ($col['name'] === 'id') {
                $hasIdColumn = true;
                break;
            }
        }

        if (! $this->primaryKeyDefined && ! $hasIdColumn) {
            throw new \LogicException(
                'A primary key must be defined for this space because Tarantool requires a unique primary index on every space. Use $table->id(), chain ->primary() on a column, or define an "id" column.'
            );
        }

        $formatEntries = [];
        foreach ($this->tarantoolColumns as $col) {
            $entry = sprintf(
                "{name = '%s', type = '%s', is_nullable = %s}",
                str_replace("'", "\\'", $col['name']),
                $col['type'],
                $col['is_nullable'] ? 'true' : 'false'
            );
            if (array_key_exists('default', $col) && $col['default'] !== null) {
                $def = $col['default'];
                $defLua = is_string($def) ? "'" . str_replace("'", "\\'", $def) . "'" : (is_bool($def) ? ($def ? 'true' : 'false') : (string) $def);
                $entry = rtrim($entry, '}') . ", default = {$defLua}}";
            }
            $formatEntries[] = $entry;
        }
        $formatLua = implode(', ', $formatEntries);

        $pkCols = is_array($this->primaryKey) ? $this->primaryKey : [$this->primaryKey];
        $pkParts = [];
        foreach ($pkCols as $pkCol) {
            $pos = 1;
            $type = 'string';
            foreach ($this->tarantoolColumns as $i => $col) {
                if ($col['name'] === $pkCol) {
                    $pos = $i + 1;
                    $type = $col['type'];
                    break;
                }
            }
            $pkParts[] = sprintf("{ field = %d, type = '%s' }", $pos, $type);
        }
        $pkPartsLua = implode(', ', $pkParts);

        $primaryFieldType = 'string';
        foreach ($this->tarantoolColumns as $col) {
            if ($col['name'] === $pkCols[0]) {
                $primaryFieldType = $col['type'];
                break;
            }
        }

        if ($this->autoIncrement && ! in_array($primaryFieldType, ['unsigned', 'integer'], true)) {
            throw new \LogicException("Auto-increment requires an integer/unsigned primary key.");
        }

        $sequenceOption = $this->autoIncrement ? ",\n                    sequence = true" : "";

        $indexScripts = [];
        $indexEnsureScripts = [];
        foreach ($this->tarantoolIndexes as $idx) {
            $parts = [];
            foreach ($idx['fields'] as $fieldName) {
                $fieldPos = 1;
                $fieldType = 'string';
                $isNullable = false;
                foreach ($this->tarantoolColumns as $i => $col) {
                    if ($col['name'] === $fieldName) {
                        $fieldPos = $i + 1;
                        $fieldType = $col['type'];
                        $isNullable = (bool) $col['is_nullable'];
                        break;
                    }
                }
                $parts[] = sprintf(
                    "{ field = %d, type = '%s', is_nullable = %s }",
                    $fieldPos,
                    $fieldType,
                    $isNullable ? 'true' : 'false'
                );
            }
            $partsLua = implode(', ', $parts);
            $safeIdxName = str_replace("'", "\\'", $idx['name']);
            $indexScripts[] = sprintf(
                "s:create_index('%s', { type = 'TREE', unique = %s, parts = { %s }, if_not_exists = true })",
                $safeIdxName,
                $idx['unique'] ? 'true' : 'false',
                $partsLua
            );
            $indexEnsureScripts[] = sprintf(
                "if s.index['%s'] == nil then s:create_index('%s', { type = 'TREE', unique = %s, parts = { %s }, if_not_exists = true }) end",
                $safeIdxName,
                $safeIdxName,
                $idx['unique'] ? 'true' : 'false',
                $partsLua
            );
        }
        $secondaryIndexesLua = implode("\n                ", $indexScripts);
        $ensureIndexesLua = implode("\n                ", $indexEnsureScripts);

        $missingFormatLua = [];
        foreach ($this->tarantoolColumns as $col) {
            $entry = sprintf(
                "{name = '%s', type = '%s', is_nullable = %s}",
                str_replace("'", "\\'", $col['name']),
                $col['type'],
                $col['is_nullable'] ? 'true' : 'false'
            );
            if (array_key_exists('default', $col) && $col['default'] !== null) {
                $def = $col['default'];
                $defLua = is_string($def) ? "'" . str_replace("'", "\\'", $def) . "'" : (is_bool($def) ? ($def ? 'true' : 'false') : (string) $def);
                $entry = rtrim($entry, '}') . ", default = {$defLua}}";
            }
            $missingFormatLua[] = sprintf(
                "if have['%s'] == nil then table.insert(f, %s) end",
                str_replace("'", "\\'", $col['name']),
                $entry
            );
        }
        $missingFormatLuaStr = implode("\n                ", $missingFormatLua);

        $safeSpace = str_replace("'", "\\'", $this->spaceName);

        $lua = sprintf("
            local space_name = '%s'
            local s = box.space[space_name]
            if s == nil then
                s = box.schema.space.create(space_name, {
                    engine = '%s',
                    if_not_exists = true
                })
                s:create_index('primary', {
                    type = 'TREE',
                    parts = { %s },
                    if_not_exists = true%s
                })
                s:format({ %s })
                %s
            else
                local f = s:format()
                local have = {}
                for _, col in ipairs(f) do have[col.name] = true end
                %s
                s:format(f)
                if s.index.primary == nil then
                    s:create_index('primary', {
                        type = 'TREE',
                        parts = { %s },
                        if_not_exists = true%s
                    })
                end
                %s
            end
        ",
            $safeSpace,
            $this->engine,
            $pkPartsLua,
            $sequenceOption,
            $formatLua,
            $secondaryIndexesLua,
            $missingFormatLuaStr,
            $pkPartsLua,
            $sequenceOption,
            $ensureIndexesLua
        );

        if (method_exists($this->connection, 'evaluateInternal')) {
            $this->connection->evaluateInternal($lua);
        } else {
            app('tarantool.connection.tarantool')->evaluate($lua);
        }
    }
    public function executeAlteration(): void
    {
        $this->syncFromFluent();

        $dropColumns = [];
        $dropIndexes = [];
        $renameColumns = [];

        foreach ($this->commands as $command) {
            if (! $command instanceof Fluent) {
                continue;
            }

            if ($command->get('name') === 'dropColumn') {
                foreach ((array) $command->get('columns') as $column) {
                    $dropColumns[] = $column;
                }
            } elseif (in_array($command->get('name'), ['dropIndex', 'dropUnique'], true)) {
                $dropIndexes[] = $command->get('index');
            } elseif ($command->get('name') === 'renameColumn') {
                $renameColumns[$command->get('from')] = $command->get('to');
            }
        }

        $quote = static fn (string $value): string =>
            "'" . str_replace(['\\', "'"], ['\\\\', "\\'"], $value) . "'";

        $luaList = static fn (array $values): string =>
            '{' . implode(', ', array_map($quote, $values)) . '}';

        $addEntries = [];
        foreach ($this->tarantoolColumns as $col) {
            if (in_array($col['name'], $dropColumns, true)) {
                continue;
            }

            $entry = sprintf(
                "{name = %s, type = %s, is_nullable = %s}",
                $quote($col['name']),
                $quote($col['type']),
                $col['is_nullable'] ? 'true' : 'false'
            );

            if (array_key_exists('default', $col) && $col['default'] !== null) {
                $def = $col['default'];
                $defLua = is_string($def)
                    ? $quote($def)
                    : (is_bool($def) ? ($def ? 'true' : 'false') : (string) $def);
                $entry = rtrim($entry, '}') . ", default = {$defLua}}";
            }

            $addEntries[] = $entry;
        }

        $indexDefs = [];
        foreach ($this->tarantoolIndexes as $idx) {
            if (array_intersect($idx['fields'], $dropColumns)) {
                continue;
            }

            $indexDefs[] = sprintf(
                "{name = %s, unique = %s, fields = %s}",
                $quote($idx['name']),
                $idx['unique'] ? 'true' : 'false',
                $luaList($idx['fields'])
            );
        }

        $renameEntries = [];
        foreach ($renameColumns as $from => $to) {
            $renameEntries[] = '[' . $quote($from) . '] = ' . $quote($to);
        }

        $lua = strtr(<<<'LUA'
            local space_name = __SPACE__
            local s = box.space[space_name]
            if s == nil then
                error('Space ' .. space_name .. ' does not exist')
            end

            local add_columns = {__ADD_COLUMNS__}
            local drop_columns = __DROP_COLUMNS__
            local drop_indexes = __DROP_INDEXES__
            local rename_columns = {__RENAME_COLUMNS__}
            local add_indexes = {__ADD_INDEXES__}

            if next(rename_columns) ~= nil then
                local f = s:format()
                local found = {}
                for _, col in ipairs(f) do
                    if rename_columns[col.name] ~= nil then
                        found[col.name] = true
                        col.name = rename_columns[col.name]
                    end
                end
                for old_name in pairs(rename_columns) do
                    if not found[old_name] then
                        error('Column ' .. old_name .. ' does not exist in space ' .. space_name)
                    end
                end
                s:format(f)
            end

            for _, index_name in ipairs(drop_indexes) do
                if s.index[index_name] ~= nil then
                    s.index[index_name]:drop()
                end
            end

            if #drop_columns > 0 then
                local f = s:format()
                local positions = {}
                for i, col in ipairs(f) do
                    positions[col.name] = i
                end

                local drop_positions = {}
                for _, column_name in ipairs(drop_columns) do
                    if positions[column_name] == nil then
                        error('Column ' .. column_name .. ' does not exist in space ' .. space_name)
                    end
                    table.insert(drop_positions, positions[column_name])
                end
                table.sort(drop_positions, function(a, b) return a > b end)

                local primary_fields = {}
                for _, part in ipairs(s.index.primary.parts) do
                    primary_fields[part.fieldno] = true
                end
                for _, position in ipairs(drop_positions) do
                    if primary_fields[position] then
                        error('Cannot drop primary key column at field ' .. position .. ' in space ' .. space_name)
                    end
                end

                local indexes_to_drop = {}
                for index_name, idx in pairs(s.index) do
                    if type(index_name) == 'string' and index_name ~= 'primary' then
                        for _, part in ipairs(idx.parts) do
                            for _, position in ipairs(drop_positions) do
                                if part.fieldno == position then
                                    indexes_to_drop[index_name] = true
                                end
                            end
                        end
                    end
                end
                for index_name in pairs(indexes_to_drop) do
                    s.index[index_name]:drop()
                end

                local drop_set = {}
                for _, position in ipairs(drop_positions) do
                    drop_set[position] = true
                end

                local new_format = {}
                local scalar_format = {}
                for i, col in ipairs(f) do
                    if not drop_set[i] then
                        table.insert(new_format, col)
                        table.insert(scalar_format, {
                            name = col.name,
                            type = 'scalar',
                            is_nullable = true,
                        })
                    end
                end

                s:format(scalar_format)

                local rows = {}
                for _, tuple in s:pairs() do
                    local key = {}
                    for _, part in ipairs(s.index.primary.parts) do
                        table.insert(key, tuple[part.fieldno])
                    end
                    table.insert(rows, {key = key, length = #tuple})
                end

                for _, row in ipairs(rows) do
                    local ops = {}
                    for _, position in ipairs(drop_positions) do
                        if position <= row.length then
                            table.insert(ops, {'#', position, 1})
                        end
                    end
                    if #ops > 0 then
                        s:update(row.key, ops)
                    end
                end

                s:format(new_format)
            end

            if #add_columns > 0 then
                local f = s:format()
                local have = {}
                for _, col in ipairs(f) do
                    have[col.name] = true
                end
                for _, col in ipairs(add_columns) do
                    if have[col.name] == nil then
                        table.insert(f, col)
                    end
                end
                s:format(f)
            end

            if #add_indexes > 0 then
                local f = s:format()
                local positions = {}
                local types = {}
                local nullables = {}
                for i, col in ipairs(f) do
                    positions[col.name] = i
                    types[col.name] = col.type
                    nullables[col.name] = col.is_nullable or false
                end

                for _, idx in ipairs(add_indexes) do
                    if s.index[idx.name] == nil then
                        local parts = {}
                        for _, field_name in ipairs(idx.fields) do
                            if positions[field_name] == nil then
                                error('Index column ' .. field_name .. ' does not exist in space ' .. space_name)
                            end
                            table.insert(parts, {
                                field = positions[field_name],
                                type = types[field_name],
                                is_nullable = nullables[field_name] or false,
                            })
                        end
                        s:create_index(idx.name, {
                            type = 'TREE',
                            unique = idx.unique,
                            parts = parts,
                            if_not_exists = true,
                        })
                    end
                end
            end
        LUA, [
            '__SPACE__' => $quote($this->spaceName),
            '__ADD_COLUMNS__' => implode(', ', $addEntries),
            '__DROP_COLUMNS__' => $luaList($dropColumns),
            '__DROP_INDEXES__' => $luaList($dropIndexes),
            '__RENAME_COLUMNS__' => implode(', ', $renameEntries),
            '__ADD_INDEXES__' => implode(', ', $indexDefs),
        ]);

        if (method_exists($this->connection, 'evaluateInternal')) {
            $this->connection->evaluateInternal($lua);
        } else {
            app('tarantool.connection.tarantool')->evaluate($lua);
        }
    }

}