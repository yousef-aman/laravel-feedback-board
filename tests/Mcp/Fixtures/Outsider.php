<?php

namespace YousefAman\FeedbackBoard\Tests\Mcp\Fixtures;

use Illuminate\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Authenticatable as AuthenticatableContract;
use Illuminate\Database\Eloquent\Model;

class Outsider extends Model implements AuthenticatableContract
{
    use Authenticatable;

    protected $table = 'outsiders';
    protected $guarded = [];
    public $timestamps = false;
}
