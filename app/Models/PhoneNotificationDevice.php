<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PhoneNotificationDevice extends Model
{
    protected $guarded = ['id'];
    protected $hidden = ['token', 'token_hash'];
    protected $casts = ['token' => 'encrypted'];
}
