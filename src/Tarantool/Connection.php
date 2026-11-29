<?php

namespace Tarantool\Nosql;

use Illuminate\Database\Connection as BaseConnection;
use Tarantool\Client\Client;
use Tarantool\Client\Packer\PurePacker;
use Tarantool\Nosql\Query\Builder;
use Tarantool\Nosql\Query\Processor;
use Tarantool\Nosql\Schema\Builder as SchemaBuilder;
use Tarantool\Nosql\Schema\Grammar;
use Tarantool\Nosql\Support\DateTimeExtension;
use Tarantool\Nosql\Support\DecimalExtension;
use Tarantool\Nosql\Concerns\ChecksLevel;

class Connection extends BaseConnection
{
    use ChecksLevel;
    protected ?Client $client = null;
    protected $transactionStream = null;
    protected $transactionBuffer = []; // array of Closure
    protected $useBufferedTransaction = false;

    public function __construct(array $config, $name = '')
    {
        parent::__construct(null, $name, '', $config);

        $this->useDefaultSchemaGrammar();
        $this->useDefaultPostProcessor();

        $uri = "tcp://" . ($config['host'] ?? '127.0.0.1') . ":" . ($config['port'] ?? 3301);

        $packer = PurePacker::fromExtensions(new DateTimeExtension(), new DecimalExtension());

        $this->client = Client::fromOptions([
            'uri'      => $uri,
            'username' => $config['username'] ?? null,
            'password' => $config['password'] ?? null,
        ], $packer);
    }

    public function getPdo() { return null; }
    public function getReadPdo() { return null; }

    public function table($table, $as = null, string $primaryKey = 'id', array $schema = [])
    {
        $database = $this->getConfig('database') ?? '';

        $spaceName = $table;
        if ($database) {
            $prefixString = "{$database}_";
            $unprefixed = str_starts_with($table, $prefixString) ? substr($table, strlen($prefixString)) : $table;
            $spaceName = "{$prefixString}{$unprefixed}";
        }

        return new Builder($this, $spaceName, $primaryKey, $schema);
    }

    public function getSchemaBuilder()
    {
        return new SchemaBuilder($this);
    }

    public function getDefaultSchemaGrammar()
    {
        return new Grammar($this);
    }

    public function getSchemaGrammar()
    {
        return $this->schemaGrammar;
    }

    public function getDefaultPostProcessor()
    {
        return new Processor();
    }

    public function getPostProcessor()
    {
        return $this->postProcessor ?? new Processor();
    }

    protected function openTransactionStream()
    {
        if (method_exists($this->client, 'getStream')) {
            return $this->client->getStream();
        }

        if (method_exists($this->client, 'getConnection')) {
            $conn = $this->client->getConnection();

            if (is_object($conn) && method_exists($conn, 'getStream')) {
                return $conn->getStream();
            }

            if (is_object($conn) && method_exists($conn, 'createStream')) {
                return $conn->createStream();
            }
        }

        if (method_exists($this->client, 'createStream')) {
            return $this->client->createStream();
        }

        return null;
    }

    public function isInBufferedTransaction(): bool
    {
        return $this->useBufferedTransaction && $this->transactions > 0;
    }

    public function bufferWrite(\Closure $fn): void
    {
        $this->transactionBuffer[] = $fn;
    }

    protected function isWriteExpression(string $expression): bool
    {
        return (bool) preg_match(
            '/:(insert|update|delete|replace|upsert)\b|box\.schema|create_space|drop_space/i',
            $expression
        );
    }

    public function getTarantoolClient()
    {
        // While buffering, Builder gets the wrapper, not the real client.
        // $wrapper->getSpace()->update() will be buffered, not executed.
        if ($this->isInBufferedTransaction()) {
            return new BufferedTarantoolClient($this->client, $this);
        }

        return $this->client;
    }

    public function evaluate(string $expression, array $parameters = [])
    {
        $this->ensureLevel('full');

        return $this->evaluateInternal($expression, $parameters);
    }

    /**
     * @internal Used by Schema\Builder and Schema\Blueprint (migrations), allowed in basic.
     * Do not call from application code.
     */
    public function evaluateInternal(string $expression, array $parameters = [])
    {
        if ($this->isInBufferedTransaction()
            && preg_match('/box\.(begin|commit|rollback)\s*\(/', $expression)) {
            return [true];
        }

        if ($this->isInBufferedTransaction() && $this->isWriteExpression($expression)) {
            $client = $this->client;
            $this->bufferWrite(function () use ($client, $expression, $parameters) {
                return $client->evaluate($expression, ...$parameters);
            });

            return [true];
        }

        $target = $this->transactionStream ?? $this->client;
        $result = $target->evaluate($expression, ...$parameters);

        if (method_exists($this->client, 'flushSpaces')
            && preg_match('/space.*(create|drop)/i', $expression)) {
            $this->client->flushSpaces();
        }

        return $result;
    }

    public function beginTransaction()
    {
        $this->ensureLevel('full');
        if ($this->transactions === 0) {
            $stream = $this->openTransactionStream();

            if ($stream !== null) {
                $this->transactionStream = $stream;
                $this->useBufferedTransaction = false;
                $this->evaluate('return box.begin()');
            } else {
                $this->transactionStream = null;
                $this->useBufferedTransaction = true;
                $this->transactionBuffer = [];
            }
        }

        $this->transactions++;
    }

    public function commit()
    {
        if ($this->transactions === 0) {
            return;
        }

        $this->transactions--;

        if ($this->transactions !== 0) {
            return;
        }

        if ($this->useBufferedTransaction) {
            $buffer = $this->transactionBuffer;
            $this->transactionBuffer = [];
            $this->useBufferedTransaction = false;

            foreach ($buffer as $fn) {
                $fn();
            }

            if (method_exists($this->client, 'flushSpaces')) {
                // Flush once after replay, spaces may have been created.
                // Keep your existing flush logic if you need per-op flush.
            }

            return;
        }

        try {
            $this->evaluate('return box.commit()');
        } finally {
            $this->transactionStream = null;
        }
    }

    public function rollBack($toLevel = null)
    {
        if ($this->transactions === 0) {
            return;
        }

        $target = $toLevel ?? $this->transactions - 1;

        if ($target > 0) {
            $this->transactions = $target;

            return;
        }

        if ($this->useBufferedTransaction) {
            $this->transactionBuffer = [];
            $this->useBufferedTransaction = false;
            $this->transactions = 0;

            return;
        }

        try {
            $this->evaluate('return box.rollback()');
        } finally {
            $this->transactions = 0;
            $this->transactionStream = null;
        }
    }

    public function transaction(\Closure $callback, $attempts = 1)
    {
        for ($i = 1; $i <= $attempts; $i++) {
            $this->beginTransaction();

            try {
                $result = $callback($this);
                $this->commit();

                return $result;
            } catch (\Throwable $e) {
                $this->rollBack();

                if ($i >= $attempts) {
                    throw $e;
                }
            }
        }
    }

}

class BufferedTarantoolClient
{
    private $real;
    private $connection;

    public function __construct($real, $connection)
    {
        $this->real = $real;
        $this->connection = $connection;
    }

    public function __call($method, $args)
    {
        if ($method === 'getSpace') {
            $realSpace = $this->real->getSpace(...$args);

            return new BufferedTarantoolSpace($realSpace, $this->connection);
        }

        if (($method === 'evaluate' || $method === 'call')
            && $this->connection->isInBufferedTransaction()) {
            $real = $this->real;
            $this->connection->bufferWrite(function () use ($real, $method, $args) {
                return $real->$method(...$args);
            });

            return [true];
        }

        return $this->real->$method(...$args);
    }
}

class BufferedTarantoolSpace
{
    private $real;
    private $connection;

    public function __construct($real, $connection)
    {
        $this->real = $real;
        $this->connection = $connection;
    }

    public function __call($method, $args)
    {
        $writes = ['insert', 'update', 'delete', 'replace', 'upsert'];

        if (in_array($method, $writes, true) && $this->connection->isInBufferedTransaction()) {
            $real = $this->real;
            $this->connection->bufferWrite(function () use ($real, $method, $args) {
                return $real->$method(...$args);
            });

            return true;
        }

        // Reads - select, get, count, etc. - run immediately.
        return $this->real->$method(...$args);
    }
}