<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Event extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'name',
        'description',
        'date',
        'start_time',
        'end_time',
        'created_by',
        'type',
        'status',
        'location',
        'organizer_id',
        'class_id',
        'original_start',
        'original_end',
        'original_location',
        'rescheduled_by',
        'rescheduled_at',
        'reschedule_reason',
    ];

    protected $casts = [
        'date' => 'date',
        'start_time' => 'datetime:H:i',
        'end_time' => 'datetime:H:i',
        'original_start' => 'datetime:H:i',
        'original_end' => 'datetime:H:i',
        'rescheduled_at' => 'datetime',
    ];

    /**
     * Always store date strictly as Y-m-d string for sargable index queries.
     */
    public function setDateAttribute($value): void
    {
        if ($value === null || $value === '') {
            $this->attributes['date'] = null;
            return;
        }

        $this->attributes['date'] = $value instanceof \DateTimeInterface
            ? $value->format('Y-m-d')
            : Carbon::parse($value)->format('Y-m-d');
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return BelongsTo<User, $this> */
    public function organizer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'organizer_id');
    }

    /** @return BelongsTo<Subject, $this> */
    public function subject(): BelongsTo
    {
        return $this->belongsTo(Subject::class, 'class_id');
    }

    /** @return HasMany<EventAttendance, $this> */
    public function attendances(): HasMany
    {
        return $this->hasMany(EventAttendance::class);
    }

    /** @return BelongsToMany<User, $this> */
    public function attendees(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'event_attendees', 'event_id', 'user_id')
                    ->withPivot('response', 'decline_reason')
                    ->withTimestamps();
    }

    /** @return HasMany<EventAttendeeGroup, $this> */
    public function attendeeGroups(): HasMany
    {
        return $this->hasMany(EventAttendeeGroup::class);
    }

    /** @return HasMany<EventRescheduleLog, $this> */
    public function rescheduleLogs(): HasMany
    {
        return $this->hasMany(EventRescheduleLog::class);
    }
    
    public function scopeVisibleTo($query, $user)
    {
        return $query->where(function($q) use ($user) {
            if ($user->isAdmin()) {
                return;
            }
            
            $q->whereIn('type', ['school_event', 'holiday'])
              ->orWhere(function($subQ) use ($user) {
                  $subQ->where('type', 'meeting')
                       ->where(function($sq) use ($user) {
                           $sq->where('organizer_id', $user->id)
                              ->orWhereHas('attendees', function($aq) use ($user) {
                                  $aq->where('user_id', $user->id);
                              });
                       });
              })
              ->orWhere(function($subQ) use ($user) {
                  $subQ->whereIn('type', ['class', 'exam']);
                  
                  if ($user->isTeacher()) {
                      $subQ->whereIn(
                          'class_id',
                          $user->relationLoaded('subjects')
                              ? $user->subjects->pluck('id')
                              : Subject::query()->select('id')->where('instructor_id', $user->id)
                      );
                  } elseif ($user->isStudent()) {
                      $subQ->whereIn('class_id', app(\App\Services\StudentScheduleService::class)->subjectsFor($user)->pluck('id')->all());
                  } elseif ($user->isParent()) {
                      $children = $user->relationLoaded('children') ? $user->children : $user->children()->get();
                      $scheduleService = app(\App\Services\StudentScheduleService::class);
                      $childSubjectIds = [];
                      foreach ($children as $child) {
                          foreach ($scheduleService->subjectsFor($child) as $subj) {
                              $childSubjectIds[] = (int) $subj->id;
                          }
                      }
                      $childSubjectIds = array_values(array_unique(array_filter($childSubjectIds)));
                      if ($childSubjectIds !== []) {
                          $subQ->whereIn('class_id', $childSubjectIds);
                      } else {
                          $subQ->whereRaw('1 = 0');
                      }
                  } else {
                      $subQ->whereRaw('1 = 0');
                  }
              });
        });
    }

    public function scopeEditableBy($query, $user)
    {
        return $query->where(function ($q) use ($user) {
            if ($user->canMutateAsAdmin()) {
                return;
            }

            if ($user->isTeacher()) {
                $q->where(function ($sq) use ($user) {
                    $sq->where('type', 'meeting')
                       ->where('organizer_id', $user->id);
                })
                ->orWhere(function ($sq) use ($user) {
                    $sq->whereIn('type', ['class', 'exam'])
                       ->whereIn(
                           'class_id',
                           $user->relationLoaded('subjects')
                               ? $user->subjects->pluck('id')
                               : Subject::query()->select('id')->where('instructor_id', $user->id)
                       );
                });
                return;
            }

            if ($user->isStudent()) {
                $q->where('type', 'meeting')
                  ->where('organizer_id', $user->id);
                return;
            }

            $q->whereRaw('1 = 0');
        });
    }
}
