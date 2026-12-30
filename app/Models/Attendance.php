<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\Activitylog\Traits\LogsActivity;
use Spatie\Activitylog\LogOptions;
/**
 * @property string|null $time_out
 * @property int|string|null $infractions
 * @property int|string|null $record_count
 * @property int|string|null $excused_count
 * @property int|string|null $total
 * @property int|string|null $present_count
 * @property int|string|null $total_sessions
 * @property int|string|null $present_sessions
 * @property string|null $last_attendance
 * @property float|int|null $rate
 */
class Attendance extends Model
{
    use SoftDeletes, LogsActivity;

    public const METHOD_AUTOMATIC_ABSENCE = 'automatic_absence';

    protected $fillable = [
        'user_id',
        'subject_id',
        'subject_code',
        'subject_name',
        'class',
        'session_id',
        'status',
        'excused',
        'excuse_note',
        'time_in',
        'time_out',
        'date',
        'latitude',
        'longitude',
        'gps_accuracy',
        'method',
        'verification_channel',
        'verification_selfie_path',
        'is_provisional',
        'device_id',
        'academic_year_id',
        'checked_in_at',
        'last_location_check_at',
        'last_latitude',
        'last_longitude',
        'last_accuracy',
        'last_distance_meters',
        'outside_since',
        'consecutive_outside_count',
        'escaped_at',
        'monitoring_status',
    ];

    protected $casts = [
        'user_id' => 'integer',
        'subject_id' => 'integer',
        'session_id' => 'integer',
        'date' => 'date:Y-m-d',
        'excused' => 'boolean',
        'is_provisional' => 'boolean',
        'checked_in_at' => 'datetime',
        'last_location_check_at' => 'datetime',
        'outside_since' => 'datetime',
        'escaped_at' => 'datetime',
        'consecutive_outside_count' => 'integer',
        'last_distance_meters' => 'float',
        'last_accuracy' => 'float',
    ];

    public function setDateAttribute($value)
    {
        $this->attributes['date'] = $value ? \Carbon\Carbon::parse($value)->format('Y-m-d') : null;
    }

    public function setStatusAttribute($value)
    {
        $this->attributes['status'] = $value ? ucfirst(strtolower(trim($value))) : 'Absent';
    }

    public function getStatusAttribute($value)
    {
        return $value ? ucfirst(strtolower(trim($value))) : 'Absent';
    }

    /** How this attendance was taken, in words people use. */
    public function methodLabel(): ?string
    {
        $method = strtolower(trim((string) $this->method));

        // Somebody absent did not check in at all, whatever the row was created with.
        if (in_array($this->status, ['Absent', 'Escaped'], true) && !$this->time_in && !$this->checked_in_at && !in_array($method, ['manual', 'teacher', 'override'], true)) {
            return null;
        }

        if (str_starts_with($method, 'qr_face')) {
            $method = 'qr';
        }

        return match ($method) {
            '' => null,
            'qr', 'qr_code', 'qr_scan', 'web' => 'Scanned QR',
            'code', 'pin', 'session_code', 'web_pin' => 'Typed the code',
            'manual_gps', 'gps' => 'Location check',
            'manual', 'teacher', 'override' => 'Marked by teacher',
            'offline_sync' => 'Scanned QR while offline',
            'peer', 'peer_snap', 'peer_biometric' => 'Helped by a classmate',
            'webauthn' => 'Fingerprint or face',
            default => \Illuminate\Support\Str::ucfirst(str_replace('_', ' ', $method)),
        };
    }

    /**
     * Arrival time for a record marked Present or Late by hand. A real check-in time is kept.
     * For an earlier day nobody knows the time, so it stays blank instead of showing when it was reviewed.
     */
    public static function manualTimeIn(?string $existing, mixed $date): ?string
    {
        if (!empty($existing)) {
            return $existing;
        }

        $now = now('Asia/Manila');

        return $date && \Carbon\Carbon::parse($date)->toDateString() === $now->toDateString() ? $now->format('H:i:s') : null;
    }

    public function isPresenceMonitoringExempt(): bool
    {
        return in_array($this->verification_channel, ['peer_biometric', 'assistant_review'], true)
            || in_array($this->method, ['peer_biometric', 'manual', 'offline_sync'], true)
            || in_array($this->monitoring_status, ['manual_verified', 'peer_verified'], true);
    }

    public function canReleaseFromPresence(): bool
    {
        return in_array($this->status, ['Present', 'Late'], true)
            && !$this->excused
            && $this->monitoring_status !== 'completed'
            && !$this->isPresenceMonitoringExempt();
    }

    /**
     * Whether a confirmed exit or blocked location has lasted past the grace period.
     * Weak signal and silence never count here: they leave no outside reading behind.
     */
    public function hasExceededPresenceGrace(int $graceMinutes, \DateTimeInterface $now): bool
    {
        $outsideReadings = (int) $this->consecutive_outside_count;
        if ($this->outside_since === null || $outsideReadings < 1 || $this->outside_since->diffInMinutes($now, false) < $graceMinutes) {
            return false;
        }

        return $outsideReadings >= 2
            || $this->last_location_check_at === null
            || $this->last_location_check_at->diffInMinutes($now, false) >= 1;
    }

    /** Record that the phone gave no clear position. This never clears a warning. */
    public function recordWeakSignal(): string
    {
        if (!in_array($this->monitoring_status, ['warning', 'unreliable_gps'], true)) {
            $this->update(['monitoring_status' => 'unreliable_gps']);
        }

        return $this->monitoring_status;
    }

    protected static function booted()
    {
        static::creating(function (self $attendance) {
            if (!empty($attendance->subject_code) && empty($attendance->subject_id)) {
                $subject = \App\Models\Subject::where('code', $attendance->subject_code)->first(['id', 'name']);
                if ($subject) {
                    $attendance->subject_id = $subject->id;
                    if (empty($attendance->subject_name)) {
                        $attendance->subject_name = $subject->name;
                    }
                }
            }
        });

        static::updated(fn (self $attendance) => app(\App\Services\LeftClassroomAlert::class)->afterUpdate($attendance));
        static::saved(fn (self $attendance) => app(\App\Services\ConsecutiveAbsences::class)->afterSave($attendance));

        static::saved(function ($attendance) {
            $isNewAbsentRecord = $attendance->wasRecentlyCreated;
            $statusChangedToAbsent = $attendance->wasChanged('status');

            if ($attendance->status === 'Absent' && ($isNewAbsentRecord || $statusChangedToAbsent) && !$attendance->excused) {
                try {
                    $student = $attendance->user;
                    if (!$student || !$student->isStudent() || !$student->isActive() || $student->student_registration_pending) {
                        return;
                    }

                    $formattedDate = $attendance->date ? $attendance->date->format('M d, Y') : 'Session';
                    $signedUrl = \Illuminate\Support\Facades\URL::temporarySignedRoute(
                        'guest.excuse',
                        now()->addDays(14),
                        ['attendance' => $attendance->id]
                    );

                    \App\Models\Notification::create([
                        'user_id' => $attendance->user_id,
                        'type' => 'absence_alert',
                        'subject_code' => $attendance->subject_code,
                        'message' => "{$student->name} was marked Absent in {$attendance->subject_code} on {$formattedDate}.",
                        'is_read' => false,
                    ]);
                    \App\View\Composers\SidebarComposer::forgetStudentCache((int) $student->id);

                    $parents = $student->parents;
                    if ($parents && $parents->isNotEmpty()) {
                        foreach ($parents as $parent) {
                            if (!$parent->isActive()) {
                                continue;
                            }

                            $prefs = is_array($parent->notification_preferences) ? $parent->notification_preferences : [];
                            if (($prefs['push_notifications'] ?? $prefs['in_app'] ?? true) !== false) {
                                \App\Models\Notification::create([
                                    'user_id' => $parent->id,
                                    'related_user_id' => $student->id,
                                    'type' => 'absence_alert',
                                    'subject_code' => $attendance->subject_code,
                                    'message' => "{$student->name} was marked Absent in {$attendance->subject_code} on {$formattedDate}.",
                                    'is_read' => false,
                                ]);
                                \App\View\Composers\SidebarComposer::forgetParentCache((int) $parent->id);
                            }

                            try {
                                $parent->notify(new \App\Notifications\AbsenceAlert($attendance, $signedUrl));
                            } catch (\Throwable $notifEx) {
                                \Illuminate\Support\Facades\Log::warning('Parent AbsenceAlert dispatch warning: ' . $notifEx->getMessage());
                            }
                        }
                    } elseif (!empty($student->guardian_email)) {
                        try {
                            \Illuminate\Support\Facades\Notification::route('mail', $student->guardian_email)
                                ->notify(new \App\Notifications\AbsenceAlert($attendance, $signedUrl));
                        } catch (\Throwable $notifEx) {
                            \Illuminate\Support\Facades\Log::warning('Guardian email AbsenceAlert warning: ' . $notifEx->getMessage());
                        }
                    }
                } catch (\Throwable $e) {
                    \Illuminate\Support\Facades\Log::warning('Attendance saved notification warning: ' . $e->getMessage());
                }
            }
        });
    }

    /**
     * Records of students only. Naming the few accounts to leave out, instead of looking up the
     * owner of every record, lets school-wide counts be answered from one index.
     *
     * @param  \Illuminate\Database\Eloquent\Builder<self>  $query
     */
    public function scopeOfStudents(\Illuminate\Database\Eloquent\Builder $query): void
    {
        $query->whereNotIn('attendances.user_id', \Illuminate\Support\Facades\DB::table('users')
            ->select('id')
            ->where(fn ($other) => $other->where('role', '!=', 'student')
                ->orWhereNull('role')
                ->orWhereNotNull('deleted_at')));
    }

    /** @var array{description: string, properties: array<string, mixed>}|null Words for the entry being written. */
    private static ?array $auditNote = null;

    /**
     * Runs a change made by hand and writes it to the audit log once: in these words, with the values
     * before and after. Without this the model adds a second, wordless entry for the same change.
     *
     * @param array<string, mixed> $properties
     * @param \Closure(): self $change
     */
    public static function auditedAs(string $description, array $properties, \Closure $change): self
    {
        self::$auditNote = ['description' => $description, 'properties' => $properties];
        try {
            $record = $change();
            $unused = self::$auditNote;
        } finally {
            self::$auditNote = null;
        }

        // Nothing that the log follows was different, but the action still belongs in it.
        if ($unused !== null) {
            activity()->performedOn($record)->causedBy(auth()->user())->withProperties($properties)->log($description);
        }

        return $record;
    }

    /** Called by the activity log just before it saves an entry about this record. */
    public function tapActivity(\Spatie\Activitylog\Contracts\Activity $activity, string $eventName): void
    {
        if (self::$auditNote === null || ! in_array($eventName, ['created', 'updated'], true)) {
            return;
        }
        $activity->description = self::$auditNote['description'];
        $activity->properties = collect($activity->properties)->merge(self::$auditNote['properties']);
        self::$auditNote = null;
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['user_id', 'subject_id', 'subject_code', 'date', 'time_in', 'status', 'excused', 'session_id'])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs();
    }

    /** @return BelongsTo<Subject, $this> */
    public function subject(): BelongsTo
    {
        return $this->belongsTo(Subject::class, 'subject_id')->withTrashed();
    }

    /** @return BelongsTo<AttendanceSession, $this> */
    public function session(): BelongsTo
    {
        return $this->belongsTo(AttendanceSession::class, 'session_id');
    }

    public function setSubjectCodeAttribute($value)
    {
        $this->attributes['subject_code'] = $value;
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return HasOne<ExcuseSubmission, $this> */
    public function excuseSubmission(): HasOne
    {
        return $this->hasOne(ExcuseSubmission::class);
    }

    /** @return HasOne<AttendanceCorrection, $this> */
    public function correction(): HasOne
    {
        return $this->hasOne(AttendanceCorrection::class)->latestOfMany();
    }

    /** @return BelongsTo<AcademicYear, $this> */
    public function academicYear(): BelongsTo
    {
        return $this->belongsTo(AcademicYear::class);
    }

    /**
     * Safely update or create an attendance record, handling soft-deleted rows and composite keys.
     */
    public static function updateOrCreateRecord(array $attributes, array $values = []): self
    {
        $allData = array_merge($attributes, $values);
        $userId = $allData['user_id'] ?? ($attributes['user_id'] ?? null);
        $date = isset($allData['date']) ? \Carbon\Carbon::parse($allData['date'])->format('Y-m-d') : null;
        $subjectId = $allData['subject_id'] ?? ($attributes['subject_id'] ?? null);
        $subjectCode = $allData['subject_code'] ?? ($attributes['subject_code'] ?? null);

        // Auto-resolve subject_id and subject_name if missing
        if (!$subjectId && $subjectCode) {
            $subject = \App\Models\Subject::where('code', $subjectCode)->first();
            if ($subject) {
                $subjectId = $subject->id;
                $allData['subject_id'] = $subject->id;
                if (empty($allData['subject_name'])) {
                    $allData['subject_name'] = $subject->name;
                }
            }
        } elseif ($subjectId && empty($allData['subject_name'])) {
            $subject = \App\Models\Subject::find($subjectId);
            if ($subject) {
                $allData['subject_name'] = $subject->name;
                if (empty($allData['subject_code'])) {
                    $allData['subject_code'] = $subject->code;
                }
            }
        }

        // 1. Primary lookup: user_id + date + (subject_id or subject_code)
        $findExisting = function () use ($attributes, $userId, $date, $subjectId, $subjectCode) {
            $inTx = \Illuminate\Support\Facades\DB::transactionLevel() > 0;
            $query = static::withTrashed();
            if ($userId && $date) {
                $query->where('user_id', $userId)->where('date', $date);
                $query->where(function ($q) use ($subjectId, $subjectCode) {
                    if ($subjectId && $subjectCode) {
                        $q->where('subject_id', $subjectId)
                          ->orWhere('subject_code', $subjectCode);
                    } elseif ($subjectId) {
                        $q->where('subject_id', $subjectId);
                    } elseif ($subjectCode) {
                        $q->where('subject_code', $subjectCode);
                    }
                });
                if ($inTx) {
                    $query->lockForUpdate();
                }
                return $query->first();
            }
            $fallback = static::withTrashed()->where($attributes);
            if ($inTx) {
                $fallback->lockForUpdate();
            }
            return $fallback->first();
        };

        $instance = $findExisting();

        if ($instance) {
            if ($instance->trashed()) {
                $instance->restore();
            }
            $instance->fill($allData);
            $instance->save();

            return $instance;
        }

        try {
            // Wrap create in a nested transaction (SQL SAVEPOINT) so a unique-key collision
            // never puts an outer PostgreSQL transaction into SQLSTATE[25P02] aborted state.
            return \Illuminate\Support\Facades\DB::transaction(static fn () => static::create($allData));
        } catch (\Illuminate\Database\QueryException $e) {
            // Check for unique key constraint collision (code 23000 or 23505)
            $instance = $findExisting();
            if ($instance) {
                if ($instance->trashed()) {
                    $instance->restore();
                }
                $instance->fill($allData);
                $instance->save();

                return $instance;
            }
            throw $e;
        }
    }

    /**
     * Create an automatic absence only when no attendance row already exists.
     * Existing Present/Late records (including soft-deleted rows) must never be
     * overwritten by a session-close or scheduled absence sweep.
     *
     * @return array{attendance: self, created: bool}
     */
    public static function createAbsentIfMissing(array $attributes, array $values = []): array
    {
        $data = array_merge($attributes, $values);
        $userId = $data['user_id'] ?? null;
        $date = isset($data['date']) ? \Carbon\Carbon::parse($data['date'])->format('Y-m-d') : null;
        $subjectId = $data['subject_id'] ?? null;
        $subjectCode = $data['subject_code'] ?? null;

        if (!$userId || !$date || (!$subjectId && !$subjectCode)) {
            throw new \InvalidArgumentException('Automatic absence requires a student, subject, and date.');
        }

        if (!$subjectId) {
            $subjectId = \App\Models\Subject::where('code', $subjectCode)->value('id');
            if ($subjectId) {
                $data['subject_id'] = $subjectId;
            }
        }

        $data['date'] = $date;
        $data['status'] = 'Absent';
        $data['method'] = self::METHOD_AUTOMATIC_ABSENCE;

        $findExisting = static function () use ($userId, $date, $subjectId, $subjectCode) {
            return static::withTrashed()
                ->where('user_id', $userId)
                ->where('date', $date)
                ->where(function ($query) use ($subjectId, $subjectCode) {
                    if ($subjectId && $subjectCode) {
                        $query->where('subject_id', $subjectId)
                            ->orWhere('subject_code', $subjectCode);
                    } elseif ($subjectId) {
                        $query->where('subject_id', $subjectId);
                    } else {
                        $query->where('subject_code', $subjectCode);
                    }
                });
        };

        try {
            return \Illuminate\Support\Facades\DB::transaction(function () use ($findExisting, $data) {
                $existing = $findExisting()->lockForUpdate()->first();
                if ($existing) {
                    return ['attendance' => $existing, 'created' => false];
                }

                return ['attendance' => static::create($data), 'created' => true];
            }, 3);
        } catch (\Illuminate\Database\QueryException $exception) {
            // Another check-in may have inserted the unique student/subject/date row first.
            $existing = $findExisting()->first();
            if ($existing) {
                return ['attendance' => $existing, 'created' => false];
            }

            throw $exception;
        }
    }
}
