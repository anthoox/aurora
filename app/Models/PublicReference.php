<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

class PublicReference extends Model
{
    public $timestamps = false;

    protected $guarded = ['*'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Public references are immutable.'));
        static::deleting(fn () => throw new LogicException('Public references are permanently reserved.'));
    }
}
