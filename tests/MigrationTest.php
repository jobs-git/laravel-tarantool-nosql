<?php

declare(strict_types=1);

use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Tarantool\Nosql\Connection;
use Tarantool\Nosql\Migrations\Repository;

// Why three cases:
// 1. Repository is created, pending migrations run once, second run is
//    empty. Proves up(), log insert, batch, and pending detection.
// 2. Repository reads return the right order. Proves getRan, getLast,
//    getMigrationBatches, and getMigrations do not chain orderBy().
// 3. Rollback step and reset run down() and delete log rows. Proves
//    the reverse path, not only migrate.

function makeMigrationConnection(): Connection
{
    return Capsule::connection();
}

function migrationTestNames(): array
{
    return [
        '2026_12_24_000001_create_migration_test_items_table',
        '2026_12_24_000002_create_migration_test_tags_table',
    ];
}

function cleanupMigrationTestSpaces(Connection $connection): void
{
    $schema = $connection->getSchemaBuilder();

    $schema->dropIfExists('migration_test_tags');
    $schema->dropIfExists('migration_test_items');
    $schema->dropIfExists('test_migrations');
}

function bindMigrationTestContainer(Connection $connection): array
{
    $capsule = new Capsule;
    $capsule->getDatabaseManager()->extend('tarantool', fn () => $connection);
    $capsule->addConnection(['driver' => 'tarantool', 'database' => 'app'], 'tarantool');
    $capsule->getDatabaseManager()->setDefaultConnection('tarantool');

    $manager = $capsule->getDatabaseManager();

    $container = new Container;
    $container->instance('db', $manager);
    $container->singleton('db.schema', fn () => $connection->getSchemaBuilder());

    Container::setInstance($container);
    Facade::clearResolvedInstances();
    Facade::setFacadeApplication($container);

    $repository = new Repository($manager, 'test_migrations');
    $migrator = new Migrator($repository, $manager, new Filesystem);
    $migrator->setConnection('tarantool');

    $container->instance('migration.repository', $repository);
    $container->instance('migrator', $migrator);

    return [$repository, $migrator];
}

function writeMigrationTestFiles(string $path): void
{
    if (! is_dir($path)) {
        mkdir($path, 0777, true);
    }

    [$items, $tags] = migrationTestNames();

    file_put_contents($path.'/'.$items.'.php', <<<'PHP'
<?php

use Tarantool\Nosql\Migrations\Migration;
use Tarantool\Nosql\Schema\Blueprint;
use Tarantool\Nosql\Schema\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('migration_test_items', function (Blueprint $table) {
            $table->id();
            $table->string('name');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('migration_test_items');
    }
};
PHP);

    file_put_contents($path.'/'.$tags.'.php', <<<'PHP'
<?php

use Tarantool\Nosql\Migrations\Migration;
use Tarantool\Nosql\Schema\Blueprint;
use Tarantool\Nosql\Schema\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('migration_test_tags', function (Blueprint $table) {
            $table->id();
            $table->string('name');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('migration_test_tags');
    }
};
PHP);
}

function migrationNamesFromRows($rows): array
{
    return collect($rows)
        ->map(fn ($row) => is_array($row) ? $row['migration'] : $row->migration)
        ->values()
        ->all();
}

beforeEach(function () {
    $this->hadTestConnection = array_key_exists('__test_tarantool_connection', $GLOBALS);
    $this->origTestConnection = $GLOBALS['__test_tarantool_connection'] ?? null;
    $this->hadTestApp = array_key_exists('__test_app', $GLOBALS);
    $this->origTestApp = $GLOBALS['__test_app'] ?? null;
    $this->origFacadeApp = Facade::getFacadeApplication();
    $this->origContainer = Container::getInstance();

    $capsuleRef = new ReflectionProperty(Capsule::class, 'instance');
    $capsuleRef->setAccessible(true);
    $this->origCapsule = $capsuleRef->getValue();

    unset($GLOBALS['__test_tarantool_connection']);
    unset($GLOBALS['__test_app']);

    $this->migrationConnection = makeMigrationConnection();
    [$this->repository, $this->migrator] = bindMigrationTestContainer($this->migrationConnection);
    $this->migrationPath = sys_get_temp_dir().'/tarantool-migration-test-'.bin2hex(random_bytes(6));

    cleanupMigrationTestSpaces($this->migrationConnection);
    writeMigrationTestFiles($this->migrationPath);
});

afterEach(function () {
    try {
        if (isset($this->migrationConnection)) {
            cleanupMigrationTestSpaces($this->migrationConnection);
        }

        if (isset($this->migrationPath) && is_dir($this->migrationPath)) {
            foreach (glob($this->migrationPath.'/*.php') ?: [] as $file) {
                unlink($file);
            }
            rmdir($this->migrationPath);
        }
    } finally {
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($this->origFacadeApp ?? null);

        if (isset($this->origContainer)) {
            Container::setInstance($this->origContainer);
        }

        if (property_exists($this, 'origCapsule')) {
            $capsuleRef = new ReflectionProperty(Capsule::class, 'instance');
            $capsuleRef->setAccessible(true);
            $capsuleRef->setValue(null, $this->origCapsule);
        }

        if ($this->hadTestConnection ?? false) {
            $GLOBALS['__test_tarantool_connection'] = $this->origTestConnection;
        } else {
            unset($GLOBALS['__test_tarantool_connection']);
        }

        if ($this->hadTestApp ?? false) {
            $GLOBALS['__test_app'] = $this->origTestApp;
        } else {
            unset($GLOBALS['__test_app']);
        }
    }
});

it('creates the repository and runs pending migrations once', function () {
    [$items, $tags] = migrationTestNames();
    $schema = $this->migrationConnection->getSchemaBuilder();

    expect(DB::connection('tarantool'))->toBe($this->migrationConnection);
    expect($this->repository->repositoryExists())->toBeFalse();

    $this->repository->createRepository();

    expect($this->repository->repositoryExists())->toBeTrue();
    expect($schema->hasTable('test_migrations'))->toBeTrue();

    $ran = $this->migrator->run([$this->migrationPath]);

    expect($ran)->toBe([
        $this->migrationPath . '/' . $items . '.php',
        $this->migrationPath . '/' . $tags . '.php',
    ]);
    expect($schema->hasTable('migration_test_items'))->toBeTrue();
    expect($schema->hasTable('migration_test_tags'))->toBeTrue();
    expect($this->repository->getRan())->toBe([$items, $tags]);
    expect($this->repository->getLastBatchNumber())->toEqual(1);
    expect($this->repository->getNextBatchNumber())->toEqual(2);

    $ranAgain = $this->migrator->run([$this->migrationPath]);

    expect($ranAgain)->toBe([]);
    expect($this->repository->getRan())->toBe([$items, $tags]);
});

it('reads the migration log without chaining orderBy', function () {
    [$items, $tags] = migrationTestNames();

    $this->repository->createRepository();
    $this->migrator->run([$this->migrationPath]);

    expect($this->repository->getRan())->toBe([$items, $tags]);
    expect(migrationNamesFromRows($this->repository->getLast()))->toBe([$tags, $items]);
    expect(migrationNamesFromRows($this->repository->getMigrations(2)))->toBe([$tags, $items]);
    expect($this->repository->getMigrationBatches())->toEqual([
        $items => 1,
        $tags => 1,
    ]);
});

it('rolls back one step and resets the rest', function () {
    [$items, $tags] = migrationTestNames();
    $schema = $this->migrationConnection->getSchemaBuilder();

    $this->repository->createRepository();
    $this->migrator->run([$this->migrationPath]);

    $rolledBack = $this->migrator->rollback([$this->migrationPath], ['step' => 1]);

    expect($rolledBack)->toBe([
        $this->migrationPath . '/' . $tags . '.php',
    ]);
    expect($schema->hasTable('migration_test_tags'))->toBeFalse();
    expect($schema->hasTable('migration_test_items'))->toBeTrue();
    expect($this->repository->getRan())->toBe([$items]);

    $reset = $this->migrator->reset([$this->migrationPath]);

    expect($reset)->toBe([
        $this->migrationPath . '/' . $items . '.php',
    ]);
    expect($schema->hasTable('migration_test_items'))->toBeFalse();
    expect($this->repository->getRan())->toBe([]);
    expect($this->repository->repositoryExists())->toBeTrue();
});