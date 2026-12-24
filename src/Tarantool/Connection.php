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
use Tarantool\Nosql\Support\StreamPacker;
use Tarantool\Nosql\Support\TransactionRequest;
use Tarantool\Nosql\Support\UuidExtension;

class Connection extends BaseConnection
{
    use ChecksLevel;
    protected ?Client $client = null;
    protected $transactionStream = null;
    protected $transactionBuffer = []; // array of Closure
    protected $useBufferedTransaction = false;
    private ?StreamPacker $streamPacker = null;
    private int $tarantoolTransactionLevel = 0;
    private bool $tarantoolRollbackOnly = false;
    private array $tarantoolAfterCommitCallbacks = [];

    public function __construct(array $config, $name = '')
    {
        parent::__construct(null, $name, '', $config);

        $this->useDefaultSchemaGrammar();
        $this->useDefaultPostProcessor();

        $uri = "tcp://" . ($config['host'] ?? '127.0.0.1') . ":" . ($config['port'] ?? 3301);

        $this->streamPacker = new StreamPacker(
            PurePacker::fromExtensions(new DateTimeExtension(), new DecimalExtension(), new UuidExtension())
        );

        $this->client = Client::fromOptions([
            'uri'      => $uri,
            'username' => $config['username'] ?? null,
            'password' => $config['password'] ?? null,
        ], $this->streamPacker);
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

    public function transaction(\Closure $callback, $attempts = 1)
    {
        if ($this->tarantoolTransactionLevel > 0) {
            try {
                return $callback($this);
            } catch (\Throwable $e) {
                $this->tarantoolRollbackOnly = true;
                throw $e;
            }
        }

        $attempts = max(1, (int) $attempts);

        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            $this->beginTransaction();

            try {
                $result = $callback($this);
            } catch (\Throwable $e) {
                $this->rollBackQuietly();

                if ($attempt < $attempts && $this->isTransactionConflict($e)) {
                    usleep(random_int(5000, 20000));
                    continue;
                }

                throw $e;
            }

            try {
                $this->commit();
            } catch (\Throwable $e) {
                $this->rollBackQuietly();

                if ($attempt < $attempts && $this->isTransactionConflict($e)) {
                    usleep(random_int(5000, 20000));
                    continue;
                }

                throw $e;
            }

            return $result;
        }
    }

    public function beginTransaction()
    {
        if ($this->tarantoolTransactionLevel > 0) {
            $this->tarantoolTransactionLevel++;
            return;
        }

        $client = $this->getTarantoolClient();

        if ($this->streamPacker === null) {
            throw new \LogicException('StreamPacker is not wired into the Tarantool client.');
        }

        $this->streamPacker->setStreamId(1);

        try {
            $timeout = (float) ($this->getConfig('transaction_timeout') ?? 30);
            $client->getHandler()->handle(
                TransactionRequest::begin($timeout > 0 ? $timeout : 30.0)
            );
        } catch (\Throwable $e) {
            $this->streamPacker->setStreamId(null);
            throw $e;
        }

        $this->tarantoolTransactionLevel = 1;
        $this->tarantoolRollbackOnly = false;
        $this->fireTransactionEvent('beganTransaction');
    }

    public function commit()
    {
        if ($this->tarantoolTransactionLevel === 0) {
            return;
        }

        if ($this->tarantoolTransactionLevel > 1) {
            $this->tarantoolTransactionLevel--;
            return;
        }

        if ($this->tarantoolRollbackOnly
            || ($this->streamPacker !== null && $this->streamPacker->hasFailed())) {
            try {
                $this->rollBack(0);
            } catch (Throwable) {
            }

            throw new \RuntimeException(
                'Tarantool transaction was rolled back because it was marked rollback-only or a request failed inside it.'
            );
        }

        $callbacks = $this->tarantoolAfterCommitCallbacks;

        try {
            $this->getTarantoolClient()->getHandler()->handle(TransactionRequest::commit());
        } catch (\Throwable $e) {
            $this->clearTransactionState();
            throw $e;
        }

        $this->clearTransactionState();
        $this->fireTransactionEvent('committed');

        foreach ($callbacks as $callback) {
            $callback();
        }
    }

    public function rollBack($toLevel = null)
    {
        if ($this->tarantoolTransactionLevel === 0) {
            return;
        }

        $toLevel = $toLevel === null ? $this->tarantoolTransactionLevel - 1 : (int) $toLevel;

        if ($toLevel < 0 || $toLevel >= $this->tarantoolTransactionLevel) {
            return;
        }

        if ($toLevel > 0) {
            $this->tarantoolRollbackOnly = true;
            $this->tarantoolTransactionLevel = $toLevel;
            return;
        }

        try {
            if ($this->streamPacker !== null && $this->streamPacker->getStreamId() !== null) {
                $this->getTarantoolClient()->getHandler()->handle(TransactionRequest::rollBack());
            }
        } finally {
            $this->clearTransactionState();
            $this->fireTransactionEvent('rollingBack');
        }
    }

    public function transactionLevel()
    {
        return $this->tarantoolTransactionLevel;
    }

    public function afterCommit($callback)
    {
        if ($this->tarantoolTransactionLevel > 0) {
            $this->tarantoolAfterCommitCallbacks[] = $callback;
            return;
        }

        $callback();
    }

    private function rollBackQuietly(): void
    {
        try {
            if ($this->tarantoolTransactionLevel > 0) {
                $this->rollBack(0);
            }
        } catch (Throwable) {
        }
    }

    private function clearTransactionState(): void
    {
        $this->tarantoolTransactionLevel = 0;
        $this->tarantoolRollbackOnly = false;
        $this->tarantoolAfterCommitCallbacks = [];
        $this->streamPacker?->setStreamId(null);
    }

    private function isTransactionConflict(\Throwable $e): bool
    {
        $message = strtolower($e->getMessage());

        return str_contains($message, 'aborted by conflict')
            || str_contains($message, 'aborted due to conflict')
            || str_contains($message, 'transaction conflict');
    }

    private function fireTransactionEvent(string $event): void
    {
        if (method_exists($this, 'fireConnectionEvent')) {
            $this->fireConnectionEvent($event);
        }
    }
    public function spacePrefix(): string
    {
        $database = $this->getConfig('database') ?? '';

        return $database ? "{$database}_" : '';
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