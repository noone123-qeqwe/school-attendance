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
 * @property bool $set_by_teacher
 * @property \Illuminate\Support\Carbon|null $updated_at
 */
class ClassLocation extends Model
{
    protected $fillable = ['subject_id', 'room', 'latitude', 'longitude', 'accuracy', 'set_by_teacher'];

    protected $casts = ['latitude' => 'float', 'longitude' => 'float', 'accuracy' => 'float', 'set_by_teacher' => 'boolean'];

    public function subject(): BelongsTo
    {
        return $this->belongsTo(Subject::class);
    }
}
