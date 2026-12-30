<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $subject_id
 * @property string $room
 * @property float $latitude
 * @property float $longitude
 * @property float $accuracy
 * @property \Illuminate\Support\Carbon|null $updated_at
 */
class ClassLocation extends Model
{
    protected $fillable = ['subject_id', 'room', 'latitude', 'longitude', 'accuracy'];

    protected $casts = ['latitude' => 'float', 'longitude' => 'float', 'accuracy' => 'float'];

    public function subject(): BelongsTo
    {
        return $this->belongsTo(Subject::class);
    }
}
