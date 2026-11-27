<?php

declare(strict_types=1);

namespace Tarantool\Nosql\Models;

use Tarantool\Nosql\Eloquent\Model as BaseModel;

class FailedJob extends BaseModel
{
    protected $table = 'failed_jobs';
    protected $primaryKey = 'uuid';
    protected $keyType = 'string';
    public $incrementing = false;
    public $timestamps = false;
    public array $schema = ['uuid', 'connection', 'queue', 'payload', 'exception', 'failed_at'];
}