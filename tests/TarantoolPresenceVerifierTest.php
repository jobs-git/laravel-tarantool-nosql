<?php

use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory as ValidatorFactory;
use Illuminate\Validation\Rule;
use Tarantool\Nosql\Eloquent\Model;
use Tarantool\Nosql\Schema\Blueprint;
use Tarantool\Nosql\Schema\Schema;
use Tarantool\Nosql\Validation\DatabasePresenceVerifier;
use Illuminate\Database\Eloquent\Model as EloquentModel;

class ValidationBasket extends Model
{
    protected $table = 'validation_baskets';

    protected $connection = 'tarantool';

    public $timestamps = false;

    public $incrementing = false;

    protected $guarded = [];

    public array $schema = ['id', 'name', 'email'];

    protected $casts = [
        'id' => 'integer',
    ];
}

beforeEach(function () {
    // Capsule::getDatabaseManager() is an instance method, so it can't be called statically.
    // bootEloquent() in tests/Pest.php already registered the manager as Eloquent's resolver.
    $manager = EloquentModel::getConnectionResolver();

    Schema::connection('tarantool')->dropIfExists('validation_baskets');
    Schema::connection('tarantool')->create('validation_baskets', function (Blueprint $table) {
        $table->integer('id')->primary();
        $table->string('name');
        $table->string('email')->index();
    });

    ValidationBasket::create([
        'id' => 1,
        'name' => 'Taken Basket',
        'email' => 'taken@example.com',
    ]);

    $this->verifier = new DatabasePresenceVerifier($manager);
    $this->verifier->setModelForTable('validation_baskets', ValidationBasket::class);

    $translator = new Translator(new ArrayLoader(), 'en');
    $this->factory = new ValidatorFactory($translator);
    $this->factory->setPresenceVerifier($this->verifier);
});

afterEach(function () {
    Schema::connection('tarantool')->dropIfExists('validation_baskets');
});

test('request validate exists passes when id exists', function () {
    $validator = $this->factory->make(
        ['basket_id' => 1],
        ['basket_id' => 'exists:validation_baskets,id']
    );

    expect($validator->passes())->toBeTrue();
});

test('request validate exists fails when id does not exist', function () {
    $validator = $this->factory->make(
        ['basket_id' => 999],
        ['basket_id' => 'exists:validation_baskets,id']
    );

    expect($validator->passes())->toBeFalse();
    expect($validator->errors()->has('basket_id'))->toBeTrue();
});

test('request validate unique passes when email is not taken', function () {
    $validator = $this->factory->make(
        ['email' => 'new@example.com'],
        ['email' => 'unique:validation_baskets,email']
    );

    expect($validator->passes())->toBeTrue();
});

test('request validate unique fails when email is already taken', function () {
    $validator = $this->factory->make(
        ['email' => 'taken@example.com'],
        ['email' => 'unique:validation_baskets,email']
    );

    expect($validator->passes())->toBeFalse();
    expect($validator->errors()->has('email'))->toBeTrue();
});

test('request validate unique ignores excluded id on update', function () {
    $validator = $this->factory->make(
        ['email' => 'taken@example.com'],
        ['email' => Rule::unique('validation_baskets', 'email')->ignore(1, 'id')]
    );

    expect($validator->passes())->toBeTrue();
});

test('request validate exists with extra condition', function () {
    $validator = $this->factory->make(
        ['basket_id' => 1],
        ['basket_id' => Rule::exists('validation_baskets', 'id')->where('name', 'Taken Basket')]
    );

    expect($validator->passes())->toBeTrue();

    $validator = $this->factory->make(
        ['basket_id' => 1],
        ['basket_id' => Rule::exists('validation_baskets', 'id')->where('name', 'Wrong Name')]
    );

    expect($validator->passes())->toBeFalse();
});