<?php

namespace Tarantool\Nosql\Models;

use Tarantool\Nosql\Eloquent\Model;

class FailedJob extends Model
{
    protected $table = 'failed_jobs';
    protected $primaryKey = 'id';
    public $incrementing = true;
    protected $keyType = 'int';
    public $timestamps = false;

    protected $schema = [
        'id',
        'uuid',
        'connection',
        'queue',
        'payload',
        'exception',
        'failed_at',
    ];

    protected $fillable = [
        'uuid',
        'connection',
        'queue',
        'payload',
        'exception',
        'failed_at',
    ];
}