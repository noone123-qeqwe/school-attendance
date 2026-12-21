<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class AuthorizedLoginDevice extends Model
{
    use HasUuids;

    protected $fillable = ['user_id', 'key_id'];
    protected $visible = ['id', 'label', 'last_used_at', 'created_at'];
    protected $casts = ['last_used_at' => 'datetime', 'remember_until' => 'datetime'];

    public static function forAccount(User $user)
    {
        return static::query()->where('user_id', $user->getKey());
    }

    public function clearRememberedLogin(): void
    {
        $this->forceFill(['remember_hash' => null, 'remember_until' => null, 'signed_in_at' => null])->save();
    }
}
