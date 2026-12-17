<?php

namespace YousefAman\FeedbackBoard\Tests\Mcp\Fixtures;

use Illuminate\Foundation\Auth\User as Authenticatable;

class Admin extends Authenticatable
{
    protected $table = 'admins';
    protected $guarded = [];
    public $timestamps = false;
}
