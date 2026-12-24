<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Tells the reader which label in a file belongs to which field. A change is saved as a new version.
 *
 * @property array<string, string> $rules
 */
class MisMappingProfile extends Model
{
    protected $fillable = ['name', 'version', 'rules', 'is_active', 'created_by'];

    protected $casts = ['version' => 'integer', 'rules' => 'array', 'is_active' => 'boolean'];

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
