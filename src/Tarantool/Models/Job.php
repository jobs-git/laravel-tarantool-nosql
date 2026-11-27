<?php

namespace Tarantool\Nosql\Models;

use Tarantool\Nosql\Eloquent\Model as BaseModel;

class Job extends BaseModel
{
    protected $table = 'jobs';
    protected $primaryKey = 'id';
    public $incrementing = false;
    public $timestamps = false;
    public array $schema = ['id', 'queue', 'payload', 'attempts', 'reserved_at', 'available_at', 'created_at'];
}