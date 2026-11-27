<?php

namespace Tarantool\Nosql\Queue;

use Illuminate\Container\Container;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Queue\DatabaseQueue as BaseDatabaseQueue;
use Illuminate\Queue\Jobs\DatabaseJob;
use Illuminate\Queue\Jobs\DatabaseJobRecord;
use Tarantool\Nosql\Query\Builder;
use Tarantool\Nosql\Support\ModelResolver;

/**
 * Database queue on a Tarantool space.
 *
 * No column layout lives in this file. The user creates a Tarantool Model for the
 * jobs table with an explicit $schema (like for any other Tarantool table). The
 * queue finds it by table name automatically, no config required.
 *
 * Column positions are looked up by name from that Model's $schema. Laravel's queue
 * protocol needs these names to exist: <primary key>, queue, payload, attempts,
 * reserved_at, available_at. If one is missing, a RuntimeException says which.
 *
 * Laravel's own DatabaseQueue relies on PDO transactions and SELECT ... FOR UPDATE.
 * Reservation here runs inside one Lua evaluate(), which is atomic in Tarantool.
 */
class DatabaseQueue extends BaseDatabaseQueue
{
    /** @var class-string|null */
    protected ?string $model = null;

    /** @var array<string,int>|null column => 1-based position, built once from the Model */
    protected ?array $layout = null;

    /** @var string[]|null */
    protected ?array $schemaColumns = null;

    public function __construct(
        ConnectionInterface $database,
        $table,
        $default = 'default',
        $retryAfter = 60,
        $dispatchAfterCommit = false,
        ?string $model = null
    ) {
        parent::__construct($database, $table, $default, $retryAfter, $dispatchAfterCommit);
        $this->model = $model;
    }

    public function setModel(string $model): static
    {
        $this->model = $model;
        $this->layout = null;
        $this->schemaColumns = null;

        return $this;
    }

    // ---------------------------------------------------------------------
    // Model / schema resolution
    // ---------------------------------------------------------------------

    /**
     * The Model class for the jobs table. An explicit setModel() / constructor
     * argument wins, otherwise it is discovered by table name, the same way the
     * validation presence verifier finds Models. No config needed.
     */
    protected function resolveModelClass(): string
    {
        if ($this->model !== null && class_exists($this->model)) {
            return $this->model;
        }

        $class = (new ModelResolver())->resolve($this->table);

        if ($class === null) {
            throw new \RuntimeException(
                "No Tarantool Model found for the '{$this->table}' table. " .
                "Create one in App\\Models extending Tarantool\\Nosql\\Eloquent\\Model " .
                "with an explicit \$schema, so the queue can read its columns from it."
            );
        }

        return $this->model = $class;
    }

    protected function newBuilder(): Builder
    {
        $instance = new ($this->resolveModelClass());

        if (! method_exists($instance, 'newTarantoolBuilder')) {
            throw new \RuntimeException(
                "Queue model [{$this->model}] must extend Tarantool\\Nosql\\Eloquent\\Model."
            );
        }

        return $instance->newTarantoolBuilder();
    }

    protected function spaceName(): string
    {
        return $this->newBuilder()->getTable();
    }

    /**
     * Column name => 1-based tuple position, taken from the Model's $schema.
     */
    protected function layout(): array
    {
        if ($this->layout !== null) {
            return $this->layout;
        }

        $builder = $this->newBuilder();
        $schema = array_values($builder->getSchema());
        $key = $builder->getPrimaryKey();

        $required = [$key, 'queue', 'payload', 'attempts', 'reserved_at', 'available_at'];
        $missing = array_values(array_diff($required, $schema));

        if ($missing !== []) {
            throw new \RuntimeException(
                "Queue model [{$this->model}] \$schema is missing required column(s): " . implode(', ', $missing) . ". " .
                "Schema is [" . implode(', ', $schema) . "]."
            );
        }

        $layout = [];
        foreach ($schema as $i => $column) {
            $layout[(string) $column] = $i + 1;
        }

        $this->schemaColumns = array_map('strval', $schema);

        return $this->layout = $layout;
    }

    // ---------------------------------------------------------------------
    // Push: go through the Model's builder, so the schema is already known
    // (the base class uses $this->database->table(), which has no schema).
    // ---------------------------------------------------------------------

    protected function pushToDatabase($queue, $payload, $delay = 0, $attempts = 0)
    {
        return $this->newBuilder()->insertGetId($this->buildDatabaseRecord(
            $this->getQueue($queue),
            $payload,
            $this->availableAt($delay),
            $attempts
        ));
    }

    // ---------------------------------------------------------------------
    // Pop / size / clear / delete / release
    // ---------------------------------------------------------------------

    /**
     * Pop the next available job, reserving it atomically.
     * Available = not reserved and available_at <= now, or reservation expired
     * (reserved_at <= now - retry_after).
     */
    public function pop($queue = null)
    {
        $queue = $this->getQueue($queue);
        $layout = $this->layout();
        $key = $this->newBuilder()->getPrimaryKey();

        $space = addslashes($this->spaceName());
        $queueEsc = addslashes($queue);
        $now = (int) $this->currentTime();
        $expire = $now - (int) $this->retryAfter;

        $pKey = $layout[$key];
        $pQueue = $layout['queue'];
        $pAttempts = $layout['attempts'];
        $pReserved = $layout['reserved_at'];
        $pAvailable = $layout['available_at'];

        $result = $this->database->getTarantoolClient()->evaluate("
            local space = box.space['{$space}']
            if space == nil then return nil end

            local found = nil
            for _, t in space:pairs() do
                if t[{$pQueue}] == '{$queueEsc}' then
                    local reserved = t[{$pReserved}]
                    local ready = (reserved == nil and t[{$pAvailable}] <= {$now})
                        or (reserved ~= nil and reserved <= {$expire})
                    if ready then
                        found = t
                        break -- primary index order, so this is the lowest key
                    end
                end
            end

            if found == nil then return nil end

            local updated = space:update(found[{$pKey}], {{'+', {$pAttempts}, 1}, {'=', {$pReserved}, {$now}}})
            if updated == nil then return nil end
            return updated:totable()
        ");

        $row = is_array($result) ? ($result[0] ?? null) : null;

        if (! is_array($row) || $row === []) {
            return null;
        }

        $record = [];
        foreach ($this->schemaColumns as $i => $column) {
            $record[$column] = $row[$i] ?? null;
        }
        // Laravel's DatabaseJob reads $record->id.
        $record['id'] = $row[$pKey - 1] ?? null;

        // The queue manager calls setContainer() in production. When the queue is
        // built by hand (tests, scripts) the container is unset, so fall back.
        $container = $this->container ?? Container::getInstance();

        return new DatabaseJob(
            $container,
            $this,
            new DatabaseJobRecord((object) $record),
            $this->connectionName,
            $queue
        );
    }

    public function size($queue = null)
    {
        $queue = $this->getQueue($queue);
        $pQueue = $this->layout()['queue'];
        $space = addslashes($this->spaceName());
        $queueEsc = addslashes($queue);

        $result = $this->database->getTarantoolClient()->evaluate("
            local space = box.space['{$space}']
            if space == nil then return 0 end
            local count = 0
            for _, tuple in space:pairs() do
                if tuple[{$pQueue}] == '{$queueEsc}' then count = count + 1 end
            end
            return count
        ");

        return (int) (is_array($result) ? ($result[0] ?? 0) : $result);
    }

    public function clear($queue = null)
    {
        $queue = $this->getQueue($queue);
        $layout = $this->layout();
        $pQueue = $layout['queue'];
        $pKey = $layout[$this->newBuilder()->getPrimaryKey()];
        $space = addslashes($this->spaceName());
        $queueEsc = addslashes($queue);

        $result = $this->database->getTarantoolClient()->evaluate("
            local space = box.space['{$space}']
            if space == nil then return 0 end
            local ids = {}
            for _, tuple in space:pairs() do
                if tuple[{$pQueue}] == '{$queueEsc}' then ids[#ids + 1] = tuple[{$pKey}] end
            end
            for _, id in ipairs(ids) do space:delete({id}) end
            return #ids
        ");

        return (int) (is_array($result) ? ($result[0] ?? 0) : $result);
    }

    /**
     * Laravel signature: deleteReserved($queue, $id).
     */
    public function deleteReserved($queue, $id)
    {
        $this->layout(); // fail early with a clear message if the Model is wrong

        $space = addslashes($this->spaceName());
        $idValue = is_numeric($id) ? (int) $id : "'" . addslashes((string) $id) . "'";

        $this->database->getTarantoolClient()->evaluate("
            local space = box.space['{$space}']
            if space == nil then return nil end
            space:delete({{$idValue}})
            return true
        ");
    }

    /**
     * Laravel signature: release($queue, $job, $delay).
     * Re-inserts the payload as a new row with the same attempts count.
     */
    public function release($queue, $job, $delay)
    {
        return $this->pushToDatabase($queue, $job->payload, $delay, $job->attempts);
    }

    /**
     * Laravel signature: deleteAndRelease($queue, $job, $delay).
     * $job is the DatabaseJob; its record holds the row.
     */
    public function deleteAndRelease($queue, $job, $delay)
    {
        $record = $job->getJobRecord();

        $this->deleteReserved($queue, $record->id);
        $this->release($queue, $record, $delay);
    }
}
