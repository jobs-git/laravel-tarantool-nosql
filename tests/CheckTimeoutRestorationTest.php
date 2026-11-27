<?php

declare(strict_types=1);

use Illuminate\Queue\SerializesModels;
use Tarantool\Nosql\Eloquent\Model;

class CheckTimeoutJob
{
    use SerializesModels;

    public function __construct(public FakeRestorationModel $item) {}
}

test('CheckTimeout can be unserialized without withCount crash', function () {
    $item = new FakeRestorationModel;
    $item->setRawAttributes([
        'id' => 999001,
        'status' => 'searching',
        'key' => 'test-key',
    ], true);
    $item->exists = true;

    $wrapper = new CheckTimeoutJob($item);

    $restored = unserialize(serialize($wrapper));

    expect($restored)->toBeInstanceOf(CheckTimeoutJob::class);
    expect((int) $restored->item['id'])->toBe(999001);
});