<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $subject_id
 * @property string $room
 * @property float $latitude
 * @property float $longitude
 * @property float $accuracy
 */
class ClassLocation extends Model
{
    protected $fillable = ['subject_id', 'room', 'latitude', 'longitude', 'accuracy'];

    protected $casts = ['latitude' => 'float', 'longitude' => 'float', 'accuracy' => 'float'];
}
