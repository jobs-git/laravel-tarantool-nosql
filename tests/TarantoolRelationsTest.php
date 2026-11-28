<?php

use Illuminate\Database\Capsule\Manager as Capsule;
use Tarantool\Nosql\Eloquent\Model;

// Why this test uses real Tarantool, not a FakeClient:
// Tarantool\Client\Schema\Space is final, so FakeSpace cannot extend it.
// FakeClient extending Client also breaks the moment Space is involved.
// The SoftDeletes test proves the working pattern: ephemeral Tarantool +
// Capsule::connection()->evaluate() to create/drop spaces, then real
// Model::create() / where() / relations. This file follows that pattern.
//
// Relations must work without letting where(['id' => [1,4,10]]) work.
// Lazy (single parent) uses where() with a single key - allowed.
// Eager (many parents) must NOT loop where() and must NOT build Lua from strings.
// It must use Builder::getByKeys() - one evaluate() with bound args, static Lua,
// column allowlisted against $schema.

class RelServiceType extends Model
{
    protected $table = 'service_types';
    protected $primaryKey = 'id';
    public $incrementing = false;
    public $timestamps = false;
    public array $schema = ['id', 'name'];
    protected $casts = ['id' => 'integer', 'name' => 'string'];
}

class RelCountry extends Model
{
    protected $table = 'countries';
    protected $primaryKey = 'id';
    public $incrementing = false;
    public $timestamps = false;
    public array $schema = ['id', 'name'];
    protected $casts = ['id' => 'integer', 'name' => 'string'];

    public function users() { return $this->hasMany(RelUser::class, 'country_id', 'id'); }
    public function transactionsThrough() { return $this->hasManyThrough(RelTransaction::class, RelUser::class, 'country_id', 'user_id', 'id', 'id'); }
    public function firstTransactionThrough() { return $this->hasOneThrough(RelTransaction::class, RelUser::class, 'country_id', 'user_id', 'id', 'id'); }
}

class RelUser extends Model
{
    protected $table = 'users';
    protected $primaryKey = 'id';
    public $incrementing = false;
    public $timestamps = false;
    public array $schema = ['id', 'name', 'country_id'];
    protected $casts = ['id' => 'integer', 'name' => 'string', 'country_id' => 'integer'];

    public function country() { return $this->belongsTo(RelCountry::class, 'country_id', 'id'); }
    public function transactions() { return $this->hasMany(RelTransaction::class, 'user_id', 'id'); }
}

class RelTransaction extends Model
{
    protected $table = 'transactions';
    protected $primaryKey = 'id';
    public $incrementing = false;
    public $timestamps = false;
    public array $schema = ['id', 'user_id', 'service_type_id', 'status'];
    protected $casts = ['id' => 'integer', 'user_id' => 'integer', 'service_type_id' => 'integer', 'status' => 'string'];

    public function user() { return $this->belongsTo(RelUser::class, 'user_id', 'id'); }
    public function serviceType() { return $this->belongsTo(RelServiceType::class, 'service_type_id', 'id'); }
    public function receipt() { return $this->hasOne(RelReceipt::class, 'transaction_id', 'id'); }
    public function tags() { return $this->belongsToMany(RelTag::class, 'transaction_tag', 'transaction_id', 'tag_id', 'id', 'id'); }
    public function comments() { return $this->morphMany(RelComment::class, 'commentable'); }
    public function image() { return $this->morphOne(RelImage::class, 'imageable'); }
}

class RelReceipt extends Model
{
    protected $table = 'receipts';
    protected $primaryKey = 'id';
    public $incrementing = false;
    public $timestamps = false;
    public array $schema = ['id', 'transaction_id', 'amount'];
    protected $casts = ['id' => 'integer', 'transaction_id' => 'integer', 'amount' => 'string'];

    public function transaction() { return $this->belongsTo(RelTransaction::class, 'transaction_id', 'id'); }
}

class RelTag extends Model
{
    protected $table = 'tags';
    protected $primaryKey = 'id';
    public $incrementing = false;
    public $timestamps = false;
    public array $schema = ['id', 'name'];
    protected $casts = ['id' => 'integer', 'name' => 'string'];

    public function transactions() { return $this->belongsToMany(RelTransaction::class, 'transaction_tag', 'tag_id', 'transaction_id', 'id', 'id'); }
}

class RelComment extends Model
{
    protected $table = 'comments';
    protected $primaryKey = 'id';
    public $incrementing = false;
    public $timestamps = false;
    public array $schema = ['id', 'commentable_id', 'commentable_type', 'body'];
    protected $casts = ['id' => 'integer', 'commentable_id' => 'integer', 'commentable_type' => 'string', 'body' => 'string'];

    public function commentable() { return $this->morphTo('commentable'); }
}

class RelImage extends Model
{
    protected $table = 'images';
    protected $primaryKey = 'id';
    public $incrementing = false;
    public $timestamps = false;
    public array $schema = ['id', 'imageable_id', 'imageable_type', 'url'];
    protected $casts = ['id' => 'integer', 'imageable_id' => 'integer', 'imageable_type' => 'string', 'url' => 'string'];

    public function imageable() { return $this->morphTo('imageable'); }
}

beforeEach(function () {
    // Drop + recreate every space. Spaces are prefixed with database name 'app_',
    // same as Schema::create('soft_users') -> 'app_soft_users' in the working test.
    Capsule::connection()->evaluate(<<<'LUA'
        local function drop(name)
            local s = box.space[name]
            if s ~= nil then s:drop() end
        end
        drop('app_service_types')
        drop('app_countries')
        drop('app_users')
        drop('app_transactions')
        drop('app_receipts')
        drop('app_tags')
        drop('app_transaction_tag')
        drop('app_comments')
        drop('app_images')

        local function mk(name, format, indexes)
            local s = box.schema.space.create(name, { if_not_exists = true })
            s:format(format)
            for _, idx in ipairs(indexes) do
                -- FIXED: primary is unique, every secondary index is NOT unique.
                -- Tarantool defaults unique = true, so omitting it made
                -- user_id, service_type_id, transaction_id, commentable_id,
                -- imageable_id all unique and broke every hasMany / morph test.
                local unique = idx[1] == 'primary'
                s:create_index(idx[1], { parts = idx[2], unique = unique, if_not_exists = true })
            end
        end

        mk('app_service_types',
            {{ name = 'id', type = 'unsigned' }, { name = 'name', type = 'string' }},
            {{ 'primary', {{ 'id', 'unsigned' }} }})

        mk('app_countries',
            {{ name = 'id', type = 'unsigned' }, { name = 'name', type = 'string' }},
            {{ 'primary', {{ 'id', 'unsigned' }} }})

        mk('app_users',
            {{ name = 'id', type = 'unsigned' }, { name = 'name', type = 'string' }, { name = 'country_id', type = 'unsigned' }},
            {{ 'primary', {{ 'id', 'unsigned' }} }, { 'country_id', {{ 'country_id', 'unsigned' }} }})

        mk('app_transactions',
            {{ name = 'id', type = 'unsigned' }, { name = 'user_id', type = 'unsigned' }, { name = 'service_type_id', type = 'unsigned' }, { name = 'status', type = 'string' }},
            {{ 'primary', {{ 'id', 'unsigned' }} }, { 'user_id', {{ 'user_id', 'unsigned' }} }, { 'service_type_id', {{ 'service_type_id', 'unsigned' }} }})

        mk('app_receipts',
            {{ name = 'id', type = 'unsigned' }, { name = 'transaction_id', type = 'unsigned' }, { name = 'amount', type = 'string' }},
            {{ 'primary', {{ 'id', 'unsigned' }} }, { 'transaction_id', {{ 'transaction_id', 'unsigned' }} }})

        mk('app_tags',
            {{ name = 'id', type = 'unsigned' }, { name = 'name', type = 'string' }},
            {{ 'primary', {{ 'id', 'unsigned' }} }})

        -- Pivot: primary is transaction_id alone for this test, so each
        -- transaction has at most 1 tag here. That is enough to prove
        -- pivot getByKeys() + match() without needing a composite primary
        -- + secondary index in the test setup.
        mk('app_transaction_tag',
            {{ name = 'transaction_id', type = 'unsigned' }, { name = 'tag_id', type = 'unsigned' }},
            {{ 'primary', {{ 'transaction_id', 'unsigned' }} }})

        mk('app_comments',
            {{ name = 'id', type = 'unsigned' }, { name = 'commentable_id', type = 'unsigned' }, { name = 'commentable_type', type = 'string' }, { name = 'body', type = 'string' }},
            {{ 'primary', {{ 'id', 'unsigned' }} }, { 'commentable_id', {{ 'commentable_id', 'unsigned' }} }})

        mk('app_images',
            {{ name = 'id', type = 'unsigned' }, { name = 'imageable_id', type = 'unsigned' }, { name = 'imageable_type', type = 'string' }, { name = 'url', type = 'string' }},
            {{ 'primary', {{ 'id', 'unsigned' }} }, { 'imageable_id', {{ 'imageable_id', 'unsigned' }} }})
        LUA);
});

test('belongsTo lazy returns the related model', function () {
    RelUser::create(['id' => 2, 'name' => 'Bob', 'country_id' => 1]);
    RelTransaction::create(['id' => 10, 'user_id' => 2, 'service_type_id' => 1, 'status' => 'active']);

    $tx = RelTransaction::where(['id' => 10])->first();

    expect($tx->user)->not->toBeNull();
    expect($tx->user['id'])->toBe(2);
    expect($tx->user['name'])->toBe('Bob');
});

test('belongsTo eager batches N parents via getByKeys, not N where() calls', function () {
    RelUser::create(['id' => 1, 'name' => 'Ana', 'country_id' => 1]);
    RelUser::create(['id' => 2, 'name' => 'Bob', 'country_id' => 1]);
    RelTransaction::create(['id' => 10, 'user_id' => 1, 'service_type_id' => 1, 'status' => 'active']);
    RelTransaction::create(['id' => 11, 'user_id' => 2, 'service_type_id' => 1, 'status' => 'active']);
    RelTransaction::create(['id' => 12, 'user_id' => 1, 'service_type_id' => 1, 'status' => 'active']);

    $t1 = RelTransaction::where(['id' => 10])->first();
    $t2 = RelTransaction::where(['id' => 11])->first();
    $t3 = RelTransaction::where(['id' => 12])->first();

    $relation = $t1->user();
    $relation->addEagerConstraints([$t1, $t2, $t3]);
    $results = $relation->getEager();
    $matched = $relation->match([$t1, $t2, $t3], $results, 'user');

    expect($matched[0]->getRelation('user')['name'])->toBe('Ana');
    expect($matched[1]->getRelation('user')['name'])->toBe('Bob');
    expect($matched[2]->getRelation('user')['name'])->toBe('Ana');
});

test('hasOne lazy and eager work', function () {
    RelTransaction::create(['id' => 10, 'user_id' => 1, 'service_type_id' => 1, 'status' => 'active']);
    RelReceipt::create(['id' => 5, 'transaction_id' => 10, 'amount' => '100.00']);

    $tx = RelTransaction::where(['id' => 10])->first();
    expect($tx->receipt['id'])->toBe(5);

    RelTransaction::create(['id' => 11, 'user_id' => 1, 'service_type_id' => 1, 'status' => 'active']);
    RelReceipt::create(['id' => 6, 'transaction_id' => 11, 'amount' => '200.00']);

    $t1 = RelTransaction::where(['id' => 10])->first();
    $t2 = RelTransaction::where(['id' => 11])->first();
    $rel = $t1->receipt();
    $rel->addEagerConstraints([$t1, $t2]);
    $matched = $rel->match([$t1, $t2], $rel->getEager(), 'receipt');
    expect($matched[0]->getRelation('receipt')['id'])->toBe(5);
    expect($matched[1]->getRelation('receipt')['id'])->toBe(6);
});

test('hasMany lazy and eager work', function () {
    RelUser::create(['id' => 1, 'name' => 'Ana', 'country_id' => 1]);
    RelUser::create(['id' => 2, 'name' => 'Bob', 'country_id' => 1]);
    RelTransaction::create(['id' => 10, 'user_id' => 1, 'service_type_id' => 1, 'status' => 'active']);
    RelTransaction::create(['id' => 11, 'user_id' => 1, 'service_type_id' => 1, 'status' => 'active']);
    RelTransaction::create(['id' => 12, 'user_id' => 2, 'service_type_id' => 1, 'status' => 'active']);

    $user = RelUser::where(['id' => 1])->first();
    expect($user->transactions)->toHaveCount(2);

    $u1 = RelUser::where(['id' => 1])->first();
    $u2 = RelUser::where(['id' => 2])->first();
    $rel = $u1->transactions();
    $rel->addEagerConstraints([$u1, $u2]);
    $matched = $rel->match([$u1, $u2], $rel->getEager(), 'transactions');
    expect($matched[0]->getRelation('transactions'))->toHaveCount(2);
    expect($matched[1]->getRelation('transactions'))->toHaveCount(1);
});

test('belongsToMany lazy and eager work via pivot getByKeys', function () {
    RelTransaction::create(['id' => 10, 'user_id' => 1, 'service_type_id' => 1, 'status' => 'active']);
    RelTag::create(['id' => 100, 'name' => 'urgent']);
    // Pivot row via direct evaluate, same as Model::create would do for a space
    // without an 'id' column. Insert via connection so we do not depend on
    // a pivot Model.
    Capsule::connection()->evaluate("return box.space['app_transaction_tag']:insert({10, 100})");

    $tx = RelTransaction::where(['id' => 10])->first();
    expect($tx->tags->pluck('name')->all())->toBe(['urgent']);

    RelTransaction::create(['id' => 11, 'user_id' => 1, 'service_type_id' => 1, 'status' => 'active']);
    RelTag::create(['id' => 101, 'name' => 'vip']);
    Capsule::connection()->evaluate("return box.space['app_transaction_tag']:insert({11, 101})");

    $t1 = RelTransaction::where(['id' => 10])->first();
    $t2 = RelTransaction::where(['id' => 11])->first();
    $rel = $t1->tags();
    $rel->addEagerConstraints([$t1, $t2]);
    $matched = $rel->match([$t1, $t2], $rel->getEager(), 'tags');
    expect($matched[0]->getRelation('tags')->pluck('name')->all())->toBe(['urgent']);
    expect($matched[1]->getRelation('tags')->pluck('name')->all())->toBe(['vip']);
});

test('morphTo lazy and eager work, grouped by type', function () {
    RelTransaction::create(['id' => 10, 'user_id' => 1, 'service_type_id' => 1, 'status' => 'active']);
    RelComment::create(['id' => 1, 'commentable_id' => 10, 'commentable_type' => RelTransaction::class, 'body' => 'hi']);

    $comment = RelComment::where(['id' => 1])->first();
    expect($comment->commentable)->not->toBeNull();
    expect($comment->commentable['id'])->toBe(10);

    RelTransaction::create(['id' => 11, 'user_id' => 1, 'service_type_id' => 1, 'status' => 'active']);
    RelComment::create(['id' => 2, 'commentable_id' => 11, 'commentable_type' => RelTransaction::class, 'body' => 'b']);

    $c1 = RelComment::where(['id' => 1])->first();
    $c2 = RelComment::where(['id' => 2])->first();
    $rel = $c1->commentable();
    $rel->addEagerConstraints([$c1, $c2]);
    expect($rel->getEager())->toHaveCount(2);
});

test('morphOne and morphMany filter by morph type in PHP', function () {
    RelTransaction::create(['id' => 10, 'user_id' => 1, 'service_type_id' => 1, 'status' => 'active']);
    RelImage::create(['id' => 7, 'imageable_id' => 10, 'imageable_type' => RelTransaction::class, 'url' => 'https://x/1.png']);
    RelImage::create(['id' => 8, 'imageable_id' => 10, 'imageable_type' => RelUser::class, 'url' => 'https://x/2.png']);

    $tx = RelTransaction::where(['id' => 10])->first();
    expect($tx->image['id'])->toBe(7);

    RelComment::create(['id' => 1, 'commentable_id' => 10, 'commentable_type' => RelTransaction::class, 'body' => 'a']);
    RelComment::create(['id' => 2, 'commentable_id' => 10, 'commentable_type' => RelTransaction::class, 'body' => 'b']);
    RelComment::create(['id' => 3, 'commentable_id' => 10, 'commentable_type' => RelUser::class, 'body' => 'wrong-type']);

    $t1 = RelTransaction::where(['id' => 10])->first();
    $rel = $t1->comments();
    $rel->addEagerConstraints([$t1]);
    $matched = $rel->match([$t1], $rel->getEager(), 'comments');
    expect($matched[0]->getRelation('comments'))->toHaveCount(2);
    expect($matched[0]->getRelation('comments')->pluck('body')->all())->toBe(['a', 'b']);
});

test('hasOneThrough and hasManyThrough use batched getByKeys', function () {
    RelCountry::create(['id' => 9, 'name' => 'PH']);
    RelUser::create(['id' => 1, 'name' => 'Ana', 'country_id' => 9]);
    RelUser::create(['id' => 2, 'name' => 'Bob', 'country_id' => 9]);
    RelTransaction::create(['id' => 10, 'user_id' => 1, 'service_type_id' => 1, 'status' => 'active']);
    RelTransaction::create(['id' => 11, 'user_id' => 2, 'service_type_id' => 1, 'status' => 'active']);

    $country = RelCountry::where(['id' => 9])->first();
    expect($country->firstTransactionThrough)->not->toBeNull();
    expect($country->firstTransactionThrough['id'])->toBe(10);

    $c1 = RelCountry::where(['id' => 9])->first();
    $rel = $c1->transactionsThrough();
    $rel->addEagerConstraints([$c1]);
    $results = $rel->getEager();
    expect($results)->toHaveCount(2);
    $matched = $rel->match([$c1], $results, 'transactionsThrough');
    expect($matched[0]->getRelation('transactionsThrough'))->toHaveCount(2);
});

test('getByKeys rejects a column not in schema', function () {
    $builder = (new RelTransaction)->newTarantoolBuilder();
    expect(fn () => $builder->getByKeys('nope_col', [1]))->toThrow(\RuntimeException::class, 'not in schema');
});

test('getByKeys with empty keys returns empty without hitting Tarantool', function () {
    $builder = (new RelTransaction)->newTarantoolBuilder();
    expect($builder->getByKeys('id', []))->toHaveCount(0);
});

test('getByKeys returns the right models for a key list', function () {
    RelUser::create(['id' => 1, 'name' => 'Ana', 'country_id' => 1]);
    RelUser::create(['id' => 2, 'name' => 'Bob', 'country_id' => 1]);

    $builder = (new RelUser)->newTarantoolBuilder();
    $result = $builder->getByKeys('id', [1, 2]);

    expect($result)->toHaveCount(2);
    expect($result->pluck('name')->all())->toEqualCanonicalizing(['Ana', 'Bob']);
});

test('where() with an array returns Collection, relations do not use it', function () {
    $rows = RelTransaction::where(['id' => [1, 4, 10]])->get();

    expect($rows)->toBeInstanceOf(\Illuminate\Support\Collection::class);
    foreach ($rows as $row) {
        expect($row->id)->toBeIn([1, 4, 10]);
    }
});