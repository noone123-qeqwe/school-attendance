<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class UserProfileAvatar extends Model
{
    protected $table = 'user_profile_avatars';

    protected $primaryKey = 'user_id';

    public $incrementing = false;

    protected $keyType = 'int';

    protected $fillable = [
        'user_id',
        'path',
        'mime_type',
        'image_base64',
    ];
}
