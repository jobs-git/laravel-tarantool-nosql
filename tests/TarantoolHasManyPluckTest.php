<?php

use Illuminate\Database\Capsule\Manager as Capsule;
use Tarantool\Nosql\Eloquent\Model;
use Tarantool\Nosql\Relations\HasMany;
use Tarantool\Nosql\Schema\Blueprint;
use Tarantool\Nosql\Schema\Schema;

class TestPluckUser extends Model
{
    protected $table = 'test_pluck_users';
    protected $primaryKey = 'id';
    public $incrementing = false;
    public $timestamps = false;

    public array $schema = ['id', 'name', 'email'];

    public function tokens(): HasMany
    {
        return $this->hasMany(TestPluckToken::class, 'user_id', 'id');
    }
}

class TestPluckToken extends Model
{
    protected $table = 'test_pluck_tokens';
    protected $primaryKey = 'id';
    public $incrementing = false;
    public $timestamps = false;

    public array $schema = ['id', 'user_id', 'token'];
}

beforeEach(function () {
    Capsule::connection()->evaluate("
        local s = box.space['app_test_pluck_users']
        if s ~= nil then s:drop() end
        local t = box.space['app_test_pluck_tokens']
        if t ~= nil then t:drop() end
    ");

    Schema::create('test_pluck_users', function (Blueprint $table) {
        $table->id('id');
        $table->string('name');
        $table->string('email');
    });

    Schema::create('test_pluck_tokens', function (Blueprint $table) {
        $table->id('id');
        $table->integer('user_id')->index();
        $table->string('token');
    });
});

afterEach(function () {
    Capsule::connection()->evaluate("
        local s = box.space['app_test_pluck_users']
        if s ~= nil then s:drop() end
        local t = box.space['app_test_pluck_tokens']
        if t ~= nil then t:drop() end
    ");
});

test('HasMany pluck returns tokens', function () {
    TestPluckUser::create(['id' => 9101, 'name' => 'Pluck User', 'email' => 'pluck@example.com']);
    TestPluckToken::create(['id' => 9201, 'user_id' => 9101, 'token' => 'token-a']);
    TestPluckToken::create(['id' => 9202, 'user_id' => 9101, 'token' => 'token-b']);

    $user = TestPluckUser::where(['id' => 9101])->first();

    // Same call as User::routeNotificationForFcm() — pluck() on the relation, not on get()
    $tokens = $user->tokens()->pluck('token');

    expect($tokens)->toBeInstanceOf(\Illuminate\Support\Collection::class);
    expect($tokens->all())->toEqualCanonicalizing(['token-a', 'token-b']);
});

test('HasMany pluck with key returns keyed collection', function () {
    TestPluckUser::create(['id' => 9101, 'name' => 'Pluck User', 'email' => 'pluck@example.com']);
    TestPluckToken::create(['id' => 9201, 'user_id' => 9101, 'token' => 'token-a']);
    TestPluckToken::create(['id' => 9202, 'user_id' => 9101, 'token' => 'token-b']);

    $user = TestPluckUser::where(['id' => 9101])->first();

    $tokens = $user->tokens()->pluck('token', 'id');

    expect($tokens->all())->toBe([
        9201 => 'token-a',
        9202 => 'token-b',
    ]);
});

test('Builder pluck returns column values', function () {
    TestPluckUser::create(['id' => 9101, 'name' => 'Pluck User', 'email' => 'pluck@example.com']);
    TestPluckUser::create(['id' => 9102, 'name' => 'Pluck User 2', 'email' => 'pluck2@example.com']);

    $emails = TestPluckUser::where(['id' => [9101, 9102]])->pluck('email');

    expect($emails)->toBeInstanceOf(\Illuminate\Support\Collection::class);
    expect($emails->all())->toEqualCanonicalizing(['pluck@example.com', 'pluck2@example.com']);
});