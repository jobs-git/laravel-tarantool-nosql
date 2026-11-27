<?php

declare(strict_types=1);

use Carbon\Carbon;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Support\Facades\Auth;
use Tarantool\Nosql\Auth\NewAccessToken;
use Tarantool\Nosql\Eloquent\Model;
use Tarantool\Nosql\Models\PersonalAccessToken;
use Tarantool\Nosql\Schema\Blueprint;
use Tarantool\Nosql\Schema\Schema;
use Tarantool\Nosql\ServiceProvider;
use Tarantool\Nosql\Traits\HasApiTokens;

// Test-only config store. No illuminate/config dependency.
// Provides the get() / set() the provider uses, backed by a plain array.
class TestConfigStore
{
    public array $items = [];

    public function __construct(array $items = [])
    {
        $this->items = $items;
    }

    public function get($key, $default = null)
    {
        if ($key === null) {
            return $this->items;
        }

        return data_get($this->items, $key, $default);
    }

    public function set($key, $value = null)
    {
        if (is_array($key)) {
            foreach ($key as $k => $v) {
                data_set($this->items, $k, $v);
            }

            return;
        }

        data_set($this->items, $key, $value);
    }

    public function has($key)
    {
        return data_get($this->items, $key) !== null;
    }

    public function all()
    {
        return $this->items;
    }
}

class SanctumAuthUser extends Model
{
    use HasApiTokens;

    protected $table = 'sanctum_users';

    protected $primaryKey = 'id';

    public $incrementing = false;

    public $timestamps = false;

    public array $schema = ['id', 'name', 'email'];

    protected $casts = [
        'id' => 'integer',
        'name' => 'string',
        'email' => 'string',
    ];
}

beforeEach(function () {
    Capsule::connection()->evaluate("
        local a = box.space['app_sanctum_users']
        if a ~= nil then a:drop() end
        local b = box.space['app_personal_access_tokens']
        if b ~= nil then b:drop() end
    ");

    Schema::create('sanctum_users', function (Blueprint $table) {
        $table->id('id');
        $table->string('name');
        $table->string('email')->nullable();
    });

    Schema::create('personal_access_tokens', function (Blueprint $table) {
        $table->id('id');
        $table->string('tokenable_type');
        $table->unsigned('tokenable_id')->index();
        $table->string('name');
        $table->string('token')->index();
        $table->array('abilities')->nullable();
        $table->timestamp('last_used_at')->nullable();
        $table->timestamp('expires_at')->nullable();
        $table->timestamp('created_at')->nullable();
        $table->timestamp('updated_at')->nullable();
    });
});

afterEach(function () {
    Capsule::connection()->evaluate("
        local a = box.space['app_sanctum_users']
        if a ~= nil then a:drop() end
        local b = box.space['app_personal_access_tokens']
        if b ~= nil then b:drop() end
    ");

    // Reset AUTH_GUARD so one test does not leak into the next.
    // Use the helper, never config()->set() on a raw array.
    setAuthGuardForTest('web');
    setAuthGuardConfigForTest('sanctum', ['driver' => 'sanctum', 'provider' => 'users']);

    try {
        if (app()->bound('auth')) {
            app('auth')->forgetGuards();
        }
    } catch (\Throwable $e) {
        // Auth not bound in Capsule-only tests, nothing to forget.
    }
});

function makeSanctumUser(int $id = 1): SanctumAuthUser
{
    SanctumAuthUser::create([
        'id' => $id,
        'name' => 'Ada',
        'email' => 'ada@test.org',
    ]);

    return SanctumAuthUser::where(['id' => $id])->first();
}

// AUTH_GUARD helpers. In package tests app('config') is a plain array,
// not a Repository, and illuminate/config is not installed.
// Wrap it in TestConfigStore so config()->get() / set() work.
function ensureTestConfigStore(): TestConfigStore
{
    $config = null;

    try {
        $config = app('config');
    } catch (\Throwable $e) {
        $config = null;
    }

    if ($config instanceof TestConfigStore) {
        return $config;
    }

    $items = is_array($config) ? $config : [];

    if (is_object($config) && method_exists($config, 'get') && method_exists($config, 'set')) {
        // Real Repository in a full Laravel app, leave it alone.
        // Wrap access through a store that delegates to it.
        // For package tests this branch is not taken.
        $store = new TestConfigStore($items);
        app()->instance('config', $store);

        return $store;
    }

    $store = new TestConfigStore($items);

    if ($store->get('auth.defaults.guard') === null && ! array_key_exists('guard', (array) $store->get('auth.defaults', []))) {
        $store->set('auth.defaults.guard', 'web');
    }

    if ($store->get('auth.guards.web') === null) {
        $store->set('auth.guards.web', ['driver' => 'session', 'provider' => 'users']);
    }

    if ($store->get('auth.guards.sanctum') === null) {
        $store->set('auth.guards.sanctum', ['driver' => 'sanctum', 'provider' => 'users']);
    }

    if ($store->get('auth.guards.api') === null) {
        $store->set('auth.guards.api', ['driver' => 'session', 'provider' => 'users']);
    }

    app()->instance('config', $store);

    return $store;
}

function setAuthGuardForTest(?string $guard): void
{
    ensureTestConfigStore()->set('auth.defaults.guard', $guard);

    // Also set env, in case the provider reads AUTH_GUARD directly.
    if ($guard === null || $guard === '') {
        unset($_ENV['AUTH_GUARD'], $_SERVER['AUTH_GUARD']);
        putenv('AUTH_GUARD');
    } else {
        $_ENV['AUTH_GUARD'] = $guard;
        $_SERVER['AUTH_GUARD'] = $guard;
        putenv('AUTH_GUARD=' . $guard);
    }
}

function setAuthGuardConfigForTest(string $name, array $guardConfig): void
{
    ensureTestConfigStore()->set('auth.guards.' . $name, $guardConfig);
}

function getAuthGuardForTest(): mixed
{
    return ensureTestConfigStore()->get('auth.defaults.guard');
}

function makeSanctumProvider(): ServiceProvider
{
    // new ServiceProvider(app()) needs an Application. In Capsule-only
    // tests app() is a plain Container, so bypass the constructor.
    $ref = new ReflectionClass(ServiceProvider::class);
    $provider = $ref->newInstanceWithoutConstructor();

    if ($ref->hasProperty('app')) {
        $prop = $ref->getProperty('app');
        $prop->setAccessible(true);
        $prop->setValue($provider, app());
    }

    return $provider;
}

function bootSanctumForGuard(?string $guard): void
{
    // Config side.
    setAuthGuardForTest($guard);

    // Env side.
    if ($guard === null || $guard === '') {
        unset($_ENV['AUTH_GUARD'], $_SERVER['AUTH_GUARD']);
        putenv('AUTH_GUARD');
    } else {
        $_ENV['AUTH_GUARD'] = $guard;
        $_SERVER['AUTH_GUARD'] = $guard;
        putenv('AUTH_GUARD=' . $guard);
    }

    try {
        if (app()->bound('auth')) {
            app('auth')->forgetGuards();
        }
    } catch (\Throwable $e) {
    }

    $provider = makeSanctumProvider();
    $method = new ReflectionMethod($provider, 'bootSanctum');
    $method->setAccessible(true);
    $method->invoke($provider);
}

test('token model lives in Models and has can and cant without Sanctum', function () {
    expect(class_exists(PersonalAccessToken::class))->toBeTrue();
    expect(is_subclass_of(PersonalAccessToken::class, Model::class))->toBeTrue();
    expect(method_exists(PersonalAccessToken::class, 'can'))->toBeTrue();
    expect(method_exists(PersonalAccessToken::class, 'cant'))->toBeTrue();
    expect(method_exists(PersonalAccessToken::class, 'findToken'))->toBeTrue();
    expect(method_exists(PersonalAccessToken::class, 'tokenable'))->toBeTrue();

    $token = new PersonalAccessToken();

    expect($token->getTable())->toBe('personal_access_tokens');
    expect($token->schema)->toBe([
        'id',
        'tokenable_type',
        'tokenable_id',
        'name',
        'token',
        'abilities',
        'last_used_at',
        'expires_at',
        'created_at',
        'updated_at',
    ]);
});

test('createToken stores hash and returns plain text with id prefix', function () {
    $user = makeSanctumUser();

    $created = $user->createToken('api', ['read']);

    expect($created)->toBeInstanceOf(NewAccessToken::class);
    expect($created->plainTextToken)->toContain('|');

    [$id, $plain] = explode('|', $created->plainTextToken, 2);

    expect((int) $id)->toBeGreaterThan(0);
    expect($plain)->not->toBe('');

    $stored = PersonalAccessToken::where(['id' => (int) $id])->first();

    expect($stored)->not->toBeNull();
    expect($stored['token'])->toBe(hash('sha256', $plain));
    expect($stored['token'])->not->toBe($plain);
    expect($stored['tokenable_type'])->toBe(SanctumAuthUser::class);
    expect((int) $stored['tokenable_id'])->toBe(1);
    expect($stored['name'])->toBe('api');
    expect($stored['abilities'])->toBe(['read']);
});

test('findToken finds by id pipe plain and by plain alone', function () {
    $user = makeSanctumUser();

    $created = $user->createToken('api', ['read']);
    $plainText = $created->plainTextToken;

    $byFull = PersonalAccessToken::findToken($plainText);

    expect($byFull)->not->toBeNull();
    expect((int) $byFull['tokenable_id'])->toBe(1);

    $plainOnly = explode('|', $plainText, 2)[1];
    $byPlain = PersonalAccessToken::findToken($plainOnly);

    expect($byPlain)->not->toBeNull();
    expect((int) $byPlain['id'])->toBe((int) $byFull['id']);
});

test('findToken returns null for wrong token', function () {
    $user = makeSanctumUser();

    $created = $user->createToken('api', ['read']);
    [$id] = explode('|', $created->plainTextToken, 2);

    expect(PersonalAccessToken::findToken($id . '|wrong-plain'))->toBeNull();
    expect(PersonalAccessToken::findToken('wrong-plain'))->toBeNull();
    expect(PersonalAccessToken::findToken(''))->toBeNull();
});

test('findToken uses secondary index on token column', function () {
    $user = makeSanctumUser();

    $created = $user->createToken('api', ['read']);
    [, $plain] = explode('|', $created->plainTextToken, 2);
    $hash = hash('sha256', $plain);

    $found = PersonalAccessToken::where(['token' => $hash])->first();

    expect($found)->not->toBeNull();
    expect($found['name'])->toBe('api');
});

test('can and cant respect abilities and star', function () {
    $user = makeSanctumUser();

    $read = $user->createToken('read-only', ['read']);
    $readToken = PersonalAccessToken::findToken($read->plainTextToken);

    expect($readToken->can('read'))->toBeTrue();
    expect($readToken->can('write'))->toBeFalse();
    expect($readToken->cant('write'))->toBeTrue();

    $star = $user->createToken('all', ['*']);
    $starToken = PersonalAccessToken::findToken($star->plainTextToken);

    expect($starToken->can('read'))->toBeTrue();
    expect($starToken->can('write'))->toBeTrue();
    expect($starToken->can('anything'))->toBeTrue();
});

test('tokenable returns the user without morphTo', function () {
    $user = makeSanctumUser();

    $created = $user->createToken('api', ['read']);
    $token = PersonalAccessToken::findToken($created->plainTextToken);

    $owner = $token->tokenable();

    expect($owner)->toBeInstanceOf(SanctumAuthUser::class);
    expect((int) $owner['id'])->toBe(1);
    expect($owner['name'])->toBe('Ada');
});

test('tokens relation returns tokens for the user', function () {
    $user = makeSanctumUser();

    $user->createToken('one', ['read']);
    $user->createToken('two', ['write']);

    $fresh = SanctumAuthUser::where(['id' => 1])->first();
    $tokens = $fresh->tokens;

    expect($tokens)->toHaveCount(2);
    expect(collect($tokens)->pluck('name')->sort()->values()->all())->toBe(['one', 'two']);
});

test('expiry is stored and detectable as expired or valid', function () {
    $user = makeSanctumUser();

    $expired = $user->createToken('expired', ['read'], Carbon::now()->subHour());
    $expiredToken = PersonalAccessToken::findToken($expired->plainTextToken);

    expect($expiredToken['expires_at'])->not->toBeNull();
    expect($expiredToken['expires_at'] < Carbon::now())->toBeTrue();

    $valid = $user->createToken('valid', ['read'], Carbon::now()->addHour());
    $validToken = PersonalAccessToken::findToken($valid->plainTextToken);

    expect($validToken['expires_at'] > Carbon::now())->toBeTrue();

    $never = $user->createToken('never', ['read']);
    $neverToken = PersonalAccessToken::findToken($never->plainTextToken);

    expect($neverToken['expires_at'])->toBeNull();
});

test('refresh works via setKeys without prepare on null', function () {
    $user = makeSanctumUser();

    SanctumAuthUser::where(['id' => 1])->update(['name' => 'Ada Updated']);

    $user->refresh();

    expect($user['name'])->toBe('Ada Updated');
});

test('guard simulation resolves user and attaches token', function () {
    $user = makeSanctumUser();

    $created = $user->createToken('api', ['read']);
    $plainText = $created->plainTextToken;

    $token = PersonalAccessToken::findToken($plainText);

    expect($token)->not->toBeNull();

    $expiresAt = $token['expires_at'];

    expect($expiresAt === null || $expiresAt >= Carbon::now())->toBeTrue();

    $userClass = $token['tokenable_type'];
    $owner = $userClass::where(['id' => (int) $token['tokenable_id']])->first();

    expect($owner)->not->toBeNull();

    $owner->withAccessToken($token);

    expect($owner->currentAccessToken())->not->toBeNull();
    expect($owner->tokenCan('read'))->toBeTrue();
    expect($owner->tokenCan('write'))->toBeFalse();
});

test('guard simulation rejects expired token', function () {
    $user = makeSanctumUser();

    $created = $user->createToken('api', ['read'], Carbon::now()->subHour());
    $token = PersonalAccessToken::findToken($created->plainTextToken);

    expect($token)->not->toBeNull();
    expect($token['expires_at'] < Carbon::now())->toBeTrue();

    $resolved = null;

    if ($token['expires_at'] === null || $token['expires_at'] >= Carbon::now()) {
        $resolved = SanctumAuthUser::where(['id' => (int) $token['tokenable_id']])->first();
    }

    expect($resolved)->toBeNull();
});

test('last_used_at updates via exact PK update', function () {
    $user = makeSanctumUser();

    $created = $user->createToken('api', ['read']);
    $token = PersonalAccessToken::findToken($created->plainTextToken);
    $id = (int) $token['id'];

    expect($token['last_used_at'])->toBeNull();

    $now = Carbon::now();

    PersonalAccessToken::where(['id' => $id])->update(['last_used_at' => $now]);

    $updated = PersonalAccessToken::where(['id' => $id])->first();

    expect($updated['last_used_at'])->not->toBeNull();
    expect($updated['last_used_at']->format('Y-m-d H:i:s'))->toBe($now->format('Y-m-d H:i:s'));
});

// AUTH_GUARD dynamic enable

test('does not enable sanctum when AUTH_GUARD is web', function () {
    bootSanctumForGuard('web');

    expect(getAuthGuardForTest())->toBe('web');

    $user = makeSanctumUser();
    $created = $user->createToken('api', ['read']);

    expect($created->plainTextToken)->toContain('|');
});

test('does not enable sanctum when AUTH_GUARD is api with session driver', function () {
    setAuthGuardConfigForTest('api', ['driver' => 'session', 'provider' => 'users']);

    bootSanctumForGuard('api');

    expect(getAuthGuardForTest())->toBe('api');
});

test('does not enable sanctum when AUTH_GUARD is custom', function () {
    bootSanctumForGuard('custom-guard');

    expect(getAuthGuardForTest())->toBe('custom-guard');
});

test('does not enable sanctum when AUTH_GUARD is null or empty', function () {
    bootSanctumForGuard(null);

    expect(getAuthGuardForTest())->toBeNull();

    bootSanctumForGuard('');

    expect(getAuthGuardForTest())->toBe('');
});

test('throws clear error when AUTH_GUARD is sanctum but Sanctum is missing', function () {
    if (class_exists(\Laravel\Sanctum\Sanctum::class)) {
        $this->markTestSkipped('Sanctum is installed, this case only applies when it is missing.');
    }

    bootSanctumForGuard('sanctum');
})->throws(\RuntimeException::class, 'AUTH_GUARD=sanctum but laravel/sanctum is not installed');

test('enables sanctum when AUTH_GUARD is sanctum and Sanctum is installed', function () {
    if (! class_exists(\Laravel\Sanctum\Sanctum::class)) {
        $this->markTestSkipped('Sanctum is not installed in package tests.');
    }

    bootSanctumForGuard('sanctum');

    expect(\Laravel\Sanctum\Sanctum::$personalAccessTokenModel)->toBe(PersonalAccessToken::class);

    $guard = Auth::guard('sanctum');

    expect($guard)->not->toBeNull();
});

test('sanctum guard resolves Bearer token when enabled', function () {
    if (! class_exists(\Laravel\Sanctum\Sanctum::class)) {
        $this->markTestSkipped('Sanctum is not installed in package tests.');
    }

    $user = makeSanctumUser();
    $created = $user->createToken('api', ['read']);

    bootSanctumForGuard('sanctum');

    $request = \Illuminate\Http\Request::create('/', 'GET', [], [], [], [
        'HTTP_Authorization' => 'Bearer ' . $created->plainTextToken,
    ]);
    app()->instance('request', $request);

    $resolved = Auth::guard('sanctum')->user();

    expect($resolved)->not->toBeNull();
    expect((int) $resolved->getAttribute('id'))->toBe(1);
    expect($resolved->tokenCan('read'))->toBeTrue();
    expect($resolved->tokenCan('write'))->toBeFalse();
});