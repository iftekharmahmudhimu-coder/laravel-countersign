<?php

declare(strict_types=1);

namespace Countersign\Tests\Fixtures;

use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

final class User extends Authenticatable
{
    use Notifiable;

    public $timestamps = false;

    protected $guarded = [];
}
