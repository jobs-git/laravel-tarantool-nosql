# Laravel Tarantool NoSQL Driver

[![Software License](https://img.shields.io/badge/license-MIT-brightgreen.svg?style=flat-square)](LICENSE)
[![PHP Version](https://img.shields.io/badge/php-%5E8.1-blue.svg?style=flat-square)](https://php.net)
[![Laravel Version](https://img.shields.io/badge/laravel-%5E10.0%20%7C%20%5E11.0%20%7C%20%5E12.0-red.svg?style=flat-square)](https://laravel.com)

A high-performance NoSQL Tarantool database driver for Laravel Eloquent, allowing you to leverage Tarantool spaces and tuples seamlessly within your Laravel applications.

This is **not** an SQL driver. Laravel believes it is talking to a query builder, but every call is translated into a Tarantool `select`, `insert`, `update`, `delete` or stored-procedure `call()`. The driver is deliberately strict:

- Models declare their columns explicitly (`$schema`). The driver never introspects the server.
- Every query is one indexed lookup, or a stored procedure.
- Returned model instances are read-only. Writes go through static query calls.
- A safety gate (`DB_CONNECTION_LEVEL`) decides whether anything that runs Lua is allowed.

## Design Philosopy

### Evaluate guards

`evaluate` sends a Lua source string to the server, which compiles and executes it with the connecting user's privileges. Two problems follow.

**Injection surface.** Interpolating a value into a Lua string makes it part of the program, not a parameter. Unlike SQL injection, which is constrained by the SQL grammar and the query's privileges, injected Lua has access to the full `box` API and the server's Lua environment. Escaping at each call site is a weak control, since a single unescaped site is sufficient. Bound arguments have no such failure mode: the script text is constant and values arrive as data.

**Per-request cost.** An `evaluate` transmits the script body and incurs parse and compile on every call. A stored procedure call transmits only the function name and arguments, and the function is compiled once. For a low-latency in-memory store, the per-call overhead of `evaluate` is avoidable.

`DB_CONNECTION_LEVEL=basic` is an allowlist built on this distinction. It permits operations that use only bound arguments: `select` (point and iterator ranges), `insert`, `update`, `delete`, and `call()` of existing procedures. No Lua is built in PHP. `DB_CONNECTION_LEVEL=full` additionally permits operations implemented with `evaluate`: multi-key lookup, relations, transactions, Sanctum, the database queue and validation.

The default is `basic` (fail closed). Raising the level is an explicit, per-environment configuration change.

Notes:

- **Privileges.** Since `basic` does not require `evaluate`, application traffic can in principle run under a user without Lua-eval privileges, reserved for `full` deployments and migrations. Verify this against your own migration and queue setup before relying on it.
- **Migrations.** `Schema::create()` constructs Lua containing the space name. The input is developer-authored migration code, not request data, but it does mean migrations require Lua execution rights even under `basic`.

### Zero-introspection

Models declare columns in `$schema`. The driver does not read the space format from the server.

- Introspection requires `evaluate` (`box.space[...]:format()`, index metadata), which conflicts with the `basic` guarantee.
- It adds round trips on cold start, or a cache that can go stale.
- Tuples are positional arrays and field names exist only in the space format. An explicit `$schema` makes the name-to-position mapping part of the code under version control, so behavior does not depend on the state of a given server.
- A missing or misordered column is detectable when the model is first used.

### Single array syntax

Eloquent provides several equivalent forms (`where('a', 1)`, `where('a', '=', 1)`, `where(['a' => 1])`, `whereIn`, `whereKey`, closures, scopes). The driver accepts one: a single associative array.

- **Mapping to the storage model.** Tarantool resolves a key through an index with an iterator type (`EQ`, `REQ`, `GT`, `GE`, `LT`, `LE`). `where(['id' => ['>' => 10]])` maps directly to `select` with `GT`. Chained or multi-column conditions imply planning and joins that Tarantool does not provide and would have to be emulated with scans.
- **Predictable cost.** Each query is one indexed lookup. Unbounded selects are rejected, so a full scan cannot occur implicitly.
- **One form per operation.** Uniform call sites simplify review and search, and avoid partially supported variants.
- **Strict validation.** Positional arguments, repeated `where()` calls and extra arguments throw, rather than being ignored.
- **Consistency with procedures.** A stored procedure receives a map, and `where([...])` is a map, so a query can move to `call()` without changing its input format.

### Other decisions

- **Read-only models.** A write is a single operation keyed by primary key. Dirty tracking and diff-on-save are not applicable, so writes are explicit static calls.
- **Multi-step logic in stored procedures.** Aggregates, multi-condition queries and atomic multi-step writes execute server-side in one round trip rather than as a sequence of client requests.
- **Explicit casts.** Type conversion follows `$casts` only. Column names (for example `created_at`) are not used to infer types. Uncast values pass through and are validated by Tarantool.
- **Errors over fallbacks.** Where Eloquent would apply an implicit behavior, the driver throws.

## Table of Contents

1. [Requirements](#requirements)
2. [Installation](#installation)
3. [Configuration](#configuration)
4. [Connection Level](#connection-level)
5. [Defining Models](#defining-models)
6. [Querying](#querying)
7. [Stored Procedures](#stored-procedures)
8. [Migrations](#migrations)
9. [Casts and Types](#casts-and-types)
10. [Relations](#relations)
11. [Sanctum, Queues and Validation](#sanctum-queues-and-validation)
12. [Differences from Standard Eloquent](#differences-from-standard-eloquent)
13. [Testing](#testing)
14. [License](#license)

## Requirements

- **PHP:** ^8.1
- **Laravel:** ^10.0 | ^11.0 | ^12.0
- **Tarantool PHP Client:** ^0.9.0 | ^0.10 | ^0.11
- **Tarantool Server:** >= 3.x

## Installation

Since this package is currently developed locally, require it in your Laravel application's `composer.json` by defining a path repository:

```json
{
    "repositories": [
        {
            "type": "path",
            "url": "../path-to-your-local-laravel-tarantool-nosql"
        }
    ]
}
```

Then install it:

```bash
composer require local/laravel-tarantool-nosql:@dev
```

The service provider (`Tarantool\Nosql\ServiceProvider`) is registered through Laravel package auto-discovery. If you have disabled auto-discovery, add it manually:

```php
// bootstrap/providers.php (Laravel 11+) or config/app.php
Tarantool\Nosql\ServiceProvider::class,
```

## Configuration

### Connection

The provider registers a `tarantool` connection automatically from `config/tarantool.php`. To define or override it explicitly, add it to `config/database.php`:

```php
'connections' => [
    'tarantool' => [
        'driver'   => 'tarantool',
        'host'     => env('DB_HOST', '127.0.0.1'),
        'port'     => env('DB_PORT', 3301),
        'username' => env('DB_USERNAME'),
        'password' => env('DB_PASSWORD'),
        'database' => env('DB_DATABASE', 'app'),
    ],
],
```

To use Tarantool as your default connection:

```env
DB_CONNECTION=tarantool
DB_HOST=127.0.0.1
DB_PORT=3301
DB_USERNAME=app
DB_PASSWORD=secret
DB_DATABASE=app
DB_CONNECTION_LEVEL=basic
```

> **`database` is a space-name prefix.** Tarantool has no databases, so the driver prefixes every space with `{database}_`. With `DB_DATABASE=app`, the `users` table is the space `app_users`. This matters when you write stored procedures or call `Model::raw()`.

### Publishing the package config

```bash
php artisan vendor:publish --tag=tarantool-config
```

This creates `config/tarantool.php`. It should contain the connection level so it survives `php artisan config:cache`:

```php
return [
    // ... host, port, username, password, database ...
    'connection_level' => env('DB_CONNECTION_LEVEL', 'basic'),
];
```

## Connection Level

The driver has a safety gate controlled by `DB_CONNECTION_LEVEL`. It defaults to `basic`, so anything not explicitly allowed fails closed.

```env
DB_CONNECTION_LEVEL=basic   # default
DB_CONNECTION_LEVEL=full
```

There are only two levels. Any other value is treated as `basic`.

| Feature | `basic` | `full` |
|---|---|---|
| Migrations / `Schema::create()` | ✅ | ✅ |
| Point lookup `where(['id' => 1])` | ✅ | ✅ |
| Range select `where(['id' => ['>' => 10]])` | ✅ | ✅ |
| `orderBy()`, `limit()`, `offset()` | ✅ | ✅ |
| `create()`, `update()`, `delete()` | ✅ | ✅ |
| `call('procedure')->where([...])` | ✅ | ✅ |
| Multi-key lookup `where(['id' => [1, 2, 3]])` | ❌ | ✅ |
| Eager loading, many-to-many, through and morph-one/many relations | ❌ | ✅ |
| `evaluate()` / `Model::raw()` | ❌ | ✅ |
| Transactions | ❌ | ✅ |
| Sanctum, database queue, failed jobs, validation (`exists:` / `unique:`) | ❌ | ✅ |

`basic` only runs operations that use bound arguments: no Lua is ever built in PHP. `full` additionally allows operations that run Lua through `evaluate()`.

Blocked operations throw a `RuntimeException`:

```
Blocked: this operation needs DB_CONNECTION_LEVEL=full, current is basic
```

**Fail-loud at boot.** If the level is `basic` and the app is configured to use a feature that needs `full`, it fails at boot with a message naming the feature, instead of silently misbehaving at runtime. That covers:

- `AUTH_GUARD=sanctum`
- a `database` queue connection that uses a Tarantool connection
- a failed-jobs store that uses a Tarantool connection

The check is skipped for `tarantool:migrate`, `package:discover`, `config:cache`, `config:clear`, `optimize:clear`, `list` and `help`, so you can install, migrate and cache config from a `basic` app.

**Where the level is read from.** The real environment is checked first, then `config('tarantool.connection_level')`, then the default `basic`.

## Defining Models

Extend `Tarantool\Nosql\Eloquent\Model` and declare the columns of the space in `$schema`.

```php
<?php

namespace App\Models;

use Tarantool\Nosql\Eloquent\Model;

class User extends Model
{
    protected $table = 'users';
    protected $primaryKey = 'id';

    public array $schema = [
        'id',
        'email',
        'status',
        'balance',
        'created_at',
        'updated_at',
        'deleted_at',
    ];

    protected $casts = [
        'id'         => 'integer',
        'balance'    => 'decimal:2',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
        'deleted_at' => 'datetime',
    ];
}
```

### The `$schema` rules

- **It is required.** A model without a non-empty `$schema` throws on first use.
- **Order matters.** Tuples are positional, so `$schema` must list the columns in the same order as the space format (the order of your migration). Columns added later are appended at the end.
- **The primary key must be in `$schema`.**
- **Soft deletes:** if the model uses `SoftDeletes`, `deleted_at` must be in `$schema`.
- **Zero introspection:** the driver never asks Tarantool what the space looks like. If `$schema` is wrong, the result is a wrong mapping or a Tarantool error.

### Why instances are read-only

Records returned from queries are immutable snapshots. These all throw:

```php
$user->name = 'x';            // RuntimeException
unset($user->name);           // RuntimeException
$user['name'] = 'x';          // RuntimeException
$user->save();                // BadMethodCallException
$user->update([...]);         // BadMethodCallException
$user->delete();              // BadMethodCallException
$user->push();                // also: touch(), increment(), decrement()
```

A Tarantool write is a single operation against a primary key. Mutating an in-memory object and diffing it back is exactly the implicit behavior this driver avoids. Use the static calls in [Querying](#querying) instead.

## Querying

All queries start from the model class:

```php
// Read one
$user = User::where(['id' => 1])->first();          // model or null
$user = User::where(['email' => 'a@x.com'])->first();

// Read many (always returns a Collection)
$users = User::where(['status' => 'active'])->get();

// Range select: >, >=, <, <=, =
$users = User::where(['created_at' => ['>=' => '2026-01-01 00:00:00']])->get();
$users = User::where(['id' => ['>' => 10]])->orderBy('id')->limit(20)->offset(40)->get();

// Create (returns the inserted record, including a sequence-generated id)
$user = User::create(['email' => 'a@x.com', 'status' => 'active']);

// Update by primary key
User::where(['id' => 1])->update(['status' => 'inactive']);

// Delete by primary key
User::where(['id' => 1])->delete();

// Insert and get the id back
$id = User::query()->insertGetId(['email' => 'b@x.com', 'status' => 'active']);

// Multi-key lookup (full level only)
$users = User::where(['id' => [1, 4, 10]])->get();
```

### The single-`where()` rule

- `where()` takes **exactly one associative array**: `where(['id' => 1])`. Positional arguments (`where('id', 1)`) throw.
- **One `where()` per query.** Chaining a second one throws.
- **One column per query.** The column must have an index named after it. The driver does not fall back to the primary index, and does not check that the index exists. A missing index or a wrong key type comes back as a Tarantool error (`Tarantool\Client\Exception\RequestFailed`).
- `where()` and `update()` accept exactly one argument. Extra arguments throw instead of being silently ignored.

### Limits, ordering and slicing

- **Default limit:** an exact match on the primary key returns 1 row, everything else returns up to 1000.
- **`orderBy()`** is allowed once per query and must use the same column as `where()`. `asc` and `desc` only.
- **Matched combinations** run natively on the index: `=` with `asc` or `desc`, `>` / `>=` with `asc`, `<` / `<=` with `desc`.
- **Mismatched combinations** (`>` with `desc`, `<` with `asc`, and so on) are fetched with the filter iterator and reversed in PHP, up to 1000 rows. They cannot be combined with `limit()` or `offset()` (it throws), except through `first()`.
- `pluck()` works on top of `get()`.

### Writes

- `update()` and `delete()` need an exact-match primary key in `where()`. Ranges, lists and other columns throw. Primary keys are cast to `int` on this path, so for non-integer keys use a [stored procedure](#stored-procedures).
- `update()` takes one non-empty associative array. `update([])`, a list, or two arguments throw.
- `created_at` and `updated_at` are filled automatically on `create()` when they exist in `$schema` and you did not provide them. `updated_at` is refreshed on `update()`.
- If `deleted_at` exists in `$schema`, `delete()` sets it to the current time instead of removing the tuple.
- Auto-increment ids come from the space's sequence. Create spaces with `$table->id()` and leave `id` out of `create()`.

## Stored Procedures

When a query does not fit the single-index model (several conditions, aggregates, atomic multi-step writes), call a Tarantool procedure. `call()` picks the procedure, `where()` supplies its input, and the terminal method decides the shape.

```php
// Read: 1 map
User::call('get_user')->where(['id' => 1])->first();
User::call('get_all_active_users')->where([])->get();

// Write: 2 maps (search map + update map)
User::call('assign_closest')
    ->where(['lat' => $lat, 'lng' => $lng])
    ->update(['status' => 'assigned']);

// Delete: 1 map
User::call('remove_user')->where(['id' => 1])->delete();
```

`call()` takes only the procedure name. Arguments always go through `where()`. `call()` is allowed in `basic` because it only invokes a procedure that already exists on the server, with bound arguments.

### The contract

| Operation | Procedure receives | Lua signature |
|---|---|---|
| `get()`, `first()`, `delete()` | 1 map | `function(params)` |
| `update()` | 2 maps | `function(search, updates)` |

For reads, the map also carries `limit`, `offset`, `order_by` and `order_dir` when you use `limit()`, `offset()` and `orderBy()`.

Return shapes:

- **Reads** may return one map, several maps, or one list of maps. All are normalized into a Collection.
- **`update()`** must return a **map** (`{id = 1, status = 'x'}`), not a tuple. Returning `space:update(...)` throws.
- **`update()` and `delete()`** return the resulting record, or `null` if the procedure returns nothing.

### Arity is not validated

The driver sends exactly 1 map for reads and deletes and 2 for updates, but it does **not** ask the server how the procedure was declared. Lua ignores extra arguments and passes `nil` for missing ones, so:

- a procedure that uses a parameter it was not given fails with Tarantool's own error (`attempt to index local 'b' (a nil value)`);
- a write procedure declared as `function(search)` that never touches `updates` will silently ignore the update.

Procedures are the developer's responsibility. Give every write procedure its own test asserting that the change actually took effect.

## Migrations

Migrations use their own directory and command, separate from Laravel's SQL migrations.

```bash
php artisan tarantool:migrate           # run all migrations
php artisan tarantool:migrate --fresh   # run down() in reverse order, then up()
```

Place files in `database/tarantool/migrations/`. They run in filename order, and each file returns an object with `up()` and `down()`:

```php
<?php

use Tarantool\Nosql\Migrations\Migration;
use Tarantool\Nosql\Schema\Blueprint;
use Tarantool\Nosql\Schema\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('email')->unique();
            $table->string('status');
            $table->decimal('balance', 12, 2);
            $table->timestamps();
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('users');
    }
};
```

Migrations are allowed in `basic`.

### Behavior

- `Schema::create()` and `Schema::table()` are additive and safe to re-run: missing columns are appended to the space format and missing indexes are created.
- Spaces are named `{database}_{table}`.
- The default engine is `memtx`. Set `$table->engine = 'vinyl';` before adding columns for a vinyl space.
- **Index names equal column names.** `->unique()` and `->index()` on a column create an index named after it, which is what `where(['column' => ...])` looks up. Composite indexes are named by their joined columns and can be used by procedures, not by `where()`.
- Available helpers: `Schema::create`, `table`, `drop`, `dropIfExists`, `hasTable`, `hasColumn`.

### Column types

| Blueprint | Tarantool type |
|---|---|
| `id()`, `increments()`, `bigIncrements()` | `unsigned` (with sequence) |
| `uuid()` | `uuid` |
| `integer()`, `bigInteger()`, `smallInteger()`, `year()` | `integer` |
| `unsignedInteger()`, `unsignedBigInteger()`, `unsigned()` | `unsigned` |
| `decimal()` | `decimal` |
| `float()`, `double()` | `double` |
| `string()`, `char()`, `text()`, `mediumText()`, `longText()`, `ulid()`, `enum()`, `time()`, `ipAddress()`, `macAddress()` | `string` |
| `boolean()` | `boolean` |
| `json()`, `jsonb()`, `map()` | `map` |
| `array()` | `array` |
| `scalar()` | `scalar` |
| `tarantoolNumber()` | `number` |
| `binary()` | `varbinary` |
| `date()`, `dateTime()`, `timestamp()` and `*Tz` variants | `datetime` |
| `timestamps()`, `softDeletes()` | nullable `datetime` |

Chain `->nullable()` and `->default(...)` like in Laravel. Only one primary key per space.

## Casts and Types

Model `$casts` drive all conversion. The driver does no format guessing.

| Cast | On write | On read |
|---|---|---|
| `decimal` / `decimal:2` | Sent as a real Tarantool decimal (accepts string, int, float or `Support\Decimal`) | **String**, scaled to the given places |
| `datetime`, `date`, `timestamp` | String or `DateTimeInterface`, sent as a Tarantool datetime | `DateTimeImmutable` |
| `array`, `json`, `object`, `collection` | Array, JSON string or object | Array, object or Collection |
| `int` / `integer`, `float`, `bool`, `string` | Coerced to the type | Coerced to the type |
| *(no cast)* | Passed through untouched | Passed through; `DateTime` values stay `DateTimeImmutable` |

Notes:

- **Integer timestamps are rejected.** A `datetime` cast given an `int`, `float` or numeric string throws `InvalidArgumentException`. Pass `'Y-m-d H:i:s'` or a `DateTime`.
- **No cast means no conversion.** If you send the wrong type, Tarantool rejects it with its own error.
- **Decimals never leak objects.** You always read a string, so you never import a decimal class to handle results. To write exact values, pass strings: `'balance' => '10.50'`.
- **`date`** casts truncate the time to midnight.

## Relations

Relations are implemented with batched key lookups instead of SQL joins. The supported types are:

`hasOne`, `hasMany`, `belongsTo`, `belongsToMany`, `hasOneThrough`, `hasManyThrough`, `morphOne`, `morphMany`, `morphTo`.

```php
class User extends Model
{
    public function posts()
    {
        return $this->hasMany(Post::class, 'user_id', 'id');
    }
}
```

- **Relations are a `full`-level feature.** Eager loading (`with()`), `belongsToMany`, the `through` relations and `morphOne` / `morphMany` use multi-key lookups, which `basic` blocks. A simple lazy load such as `hasOne`, `hasMany` or `belongsTo` through property access uses a single-key lookup, but do not rely on that in `basic`.
- **Every foreign key needs an index** named after the column, because relations resolve through `where()` and batched key lookups. A `belongsToMany` pivot space needs an index on its foreign pivot key.
- **Relations are read-only.** There is no `attach()`, `sync()` or `save()`. Write pivot rows and related records with `create()`.
- **Mixed apps:** to define a relation from an SQL model to a Tarantool model, add the `Tarantool\Nosql\Relations\HasRelations` trait to the SQL model.
- `withCount()`, `withAggregate()` and `without()` are accepted and ignored.

## Sanctum, Queues and Validation

These features run Lua through `evaluate()` or need multi-key lookups, so they require `DB_CONNECTION_LEVEL=full`. In `basic` they are not registered, and the app fails at boot if it is configured to use them.

### Sanctum

Requires `laravel/sanctum`.

```env
AUTH_GUARD=sanctum
DB_CONNECTION_LEVEL=full
```

Add the trait to your user model (which must be a Tarantool model with an integer primary key):

```php
use Tarantool\Nosql\Traits\HasApiTokens;

class User extends Model
{
    use HasApiTokens;
}
```

Create the token space:

```php
Schema::create('personal_access_tokens', function (Blueprint $table) {
    $table->id();
    $table->string('tokenable_type');
    $table->unsignedBigInteger('tokenable_id');
    $table->string('name');
    $table->string('token')->unique();
    $table->array('abilities')->nullable();
    $table->dateTime('last_used_at')->nullable();
    $table->dateTime('expires_at')->nullable();
    $table->timestamps();
});
```

Issue and use tokens as usual:

```php
$token = $user->createToken('mobile', ['orders:read'])->plainTextToken;
```

Requests with `Authorization: Bearer <id|token>` are resolved against Tarantool. Token hashes are stored as SHA-256.

### Database queue

Create the `jobs` and `failed_jobs` spaces. The column names below are required, and `$schema` order must match:

```php
Schema::create('jobs', function (Blueprint $table) {
    $table->id();
    $table->string('queue');
    $table->string('payload');
    $table->unsignedInteger('attempts');
    $table->dateTime('reserved_at')->nullable();
    $table->dateTime('available_at');
    $table->dateTime('created_at');
});

Schema::create('failed_jobs', function (Blueprint $table) {
    $table->id();
    $table->string('uuid')->unique();
    $table->string('connection');
    $table->string('queue');
    $table->string('payload');
    $table->string('exception');
    $table->dateTime('failed_at');
});
```

Point the queue at the Tarantool connection:

```php
// config/queue.php
'connections' => [
    'database' => [
        'driver'      => 'database',
        'connection'  => 'tarantool',
        'table'       => 'jobs',
        'queue'       => 'default',
        'retry_after' => 90,
    ],
],

'failed' => [
    'driver'   => 'database-uuids',
    'database' => 'tarantool',
    'table'    => 'failed_jobs',
],
```

The package ships default `Job` and `FailedJob` models. To use your own, create a Tarantool model for the `jobs` or `failed_jobs` table in `App\Models`: it is discovered automatically and takes precedence. Reservation runs inside one atomic Lua call, so concurrent workers cannot take the same job. Note that `pop()` scans the space, so keep the table small by pruning finished work.

### Validation

`exists:` and `unique:` rules resolve against Tarantool models automatically. Models are discovered in `App\Models` by table name.

```php
'email' => ['required', 'email', 'unique:users,email'],
'team'  => ['exists:tarantool.teams,id'],
```

- The checked column needs an index named after it.
- A rule on a Tarantool table with no matching model throws an error that names the table.
- A SQL table in an app whose default connection is Tarantool must be qualified: `exists:mysql.orders,id`.
- At most 1000 matching rows are inspected per check.

## Differences from Standard Eloquent

| Standard Eloquent | Here | Use instead |
|---|---|---|
| `User::find(1)` | Throws | `User::where(['id' => 1])->first()` |
| `User::all()` | Not available | `User::where([...])->get()` |
| `$user->save()` | Throws | `User::where(['id' => $id])->update([...])` |
| `$user->name = 'x'` | Throws | `User::where(['id' => $id])->update(['name' => 'x'])` |
| `$user->delete()` | Throws | `User::where(['id' => $id])->delete()` |
| `$user->increment('n')`, `touch()`, `push()` | Throw | `update()` or a stored procedure |
| `where('id', 1)` (positional) | Throws | `where(['id' => 1])` |
| `where(...)->where(...)` (chained) | Throws | One array, one indexed column, or a stored procedure |
| Several conditions per query | Not supported | A stored procedure |
| `whereIn('id', [1, 2])` | `full` only | `where(['id' => [1, 2]])` |
| Unbounded `get()` | Blocked | Always pass `where()` |
| Multiple `orderBy()` | Throws | One `orderBy()`, on the `where()` column |
| `paginate()` | Throws | `limit()` and `offset()` |
| Joins, aggregates (`count()`, `sum()`) | Not supported | A stored procedure |
| `update()` / `delete()` on a range or list | Throws | Update by primary key, or a stored procedure |
| `Model::raw($lua)` / `evaluate()` | `full` only | `call('procedure')` |
| `DB::transaction()` | `full` only | A stored procedure for atomic multi-step writes |
| Dynamic `$model->relation()->attach()` | Not available | `create()` on the pivot model |

Not blocked: `first()`, `firstOrFail()`, `sole()`, `get()`, `pluck()`, `create()`, `insert()`, `insertGetId()`, `with()` (`full`), `whereKey()` (single key in `basic`).

## Testing

The test suite runs against a throwaway Tarantool instance. `tests/test.sh` does everything:

1. creates a temporary directory and boots Tarantool on port `3311` inside it
2. creates a temporary Composer project that installs the package (as a copy) and Pest
3. copies the tests into it and runs `vendor/bin/pest`
4. kills Tarantool and deletes the directory on exit

Requirements: `tarantool`, `composer` and PHP on your `PATH`.

```bash
./tests/test.sh                                # full level (default for tests)
DB_CONNECTION_LEVEL=basic ./tests/test.sh      # basic level
```

`tests/Pest.php` sets `DB_CONNECTION_LEVEL` to `full` unless you pass another value, and bootstraps a Capsule connection to the ephemeral instance.

### Running under `basic`

A full run cannot pass completely under `basic`, because many tests exercise `full`-only features. Run both levels in CI:

- **Full run:** the entire suite should be green.
- **Basic run:** tests for `full`-only features are skipped, and the gate tests verify that blocked operations throw.

Skip tests that need `full`:

```php
// tests/Pest.php
function isBasic(): bool
{
    return strtolower((string) getenv('DB_CONNECTION_LEVEL')) === 'basic';
}

// in a test file
test('multi-key lookup', function () {
    // ...
})->skip(fn () => isBasic(), 'needs DB_CONNECTION_LEVEL=full');
```

Gate tests that run only under `basic`:

```php
test('basic blocks evaluate', function () {
    Capsule::connection()->evaluate('return 1');
})->throws(\RuntimeException::class, 'Blocked')
  ->skip(fn () => ! isBasic(), 'basic-only');

test('basic blocks multi-key where', function () {
    User::where(['id' => [1, 2, 3]]);
})->throws(\RuntimeException::class, 'Blocked')
  ->skip(fn () => ! isBasic(), 'basic-only');
```

Test setup and inspection code that needs to run Lua in both levels should call `Capsule::connection()->evaluateInternal(...)`, which is the same path migrations use and is not gated. It is internal: do not call it from application code.

## License

This package is open-sourced software licensed under the [MIT license](LICENSE).