<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * @property \Illuminate\Database\Eloquent\Relations\Pivot|null $pivot
 * @property bool|null $has_attendance_today
 * @property int|string|null $attendance_count_today
 * @property float|int|null $class_health
 * @property-read string|null $start_time
 * @property-read string|null $end_time
 * @property-read string $days
 */
class Subject extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'code',
        'name',
        'year_level',
        'semester',
        'course',
        'units',
        'instructor',
        'instructor_id',
        'section',
        'academic_year_id',
        'mis_section_no',
        'mis_subject_code',
    ];

    /** @return BelongsTo<User, $this> */
    public function instructorUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'instructor_id');
    }

    /** @return BelongsTo<User, $this> */
    public function instructor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'instructor_id');
    }

    /**
     * The term this class belongs to. Classes without one always run.
     *
     * @return BelongsTo<AcademicYear, $this>
     */
    public function academicYear(): BelongsTo
    {
        return $this->belongsTo(AcademicYear::class);
    }

    /**
     * Classes of the current term, plus classes without a term.
     *
     * @param Builder<self> $query
     */
    public function scopeInCurrentTerm(Builder $query): void
    {
        $currentId = AcademicYear::currentId();

        $query->where(function (Builder $q) use ($currentId): void {
            $q->whereNull('subjects.academic_year_id');
            if ($currentId !== null) {
                $q->orWhere('subjects.academic_year_id', $currentId);
            }
        });
    }

    public function isInCurrentTerm(): bool
    {
        return $this->academic_year_id === null || (bool) $this->academicYear?->is_current;
    }

    /** Whether the class runs on this date: its term is current and the date is inside the term. */
    public function runsOn(CarbonInterface $date): bool
    {
        if ($this->academic_year_id === null) {
            return true;
        }

        $term = $this->academicYear;
        $day = $date->toDateString();

        return $term !== null
            && $term->is_current
            && $day >= $term->start_date->toDateString()
            && $day <= $term->end_date->toDateString();
    }

    /** Added to the "saved" message when the class does not run yet. */
    public function startsLaterNote(): string
    {
        $term = $this->academicYear;

        return $term === null || $term->is_current ? '' : " It starts with {$term->semester_label} {$term->name}.";
    }

    /** Classes from MIS take their students only from enrollments, never from matching profiles. */
    public function isFromMis(): bool
    {
        return $this->mis_section_no !== null;
    }

    /** @return HasMany<Schedule, $this> */
    public function schedules(): HasMany
    {
        return $this->hasMany(Schedule::class);
    }

    /** @return HasMany<SubjectMaterial, $this> */
    public function materials(): HasMany
    {
        return $this->hasMany(SubjectMaterial::class);
    }

    /** @return BelongsToMany<User, $this> */
    public function enrolledStudents(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'enrollments', 'subject_id', 'user_id')
                    ->where('role', 'student')
                    ->withTimestamps();
    }

    /** @return HasMany<ClassStudentAssistant, $this> */
    public function studentAssistantAssignments(): HasMany
    {
        return $this->hasMany(ClassStudentAssistant::class);
    }

    public static function normalizeSemesterValue(mixed $value): ?int
    {
        $raw = strtolower(trim((string) $value));

        return match ($raw) {
            '1', '1st', '1st semester', 'first', 'first semester' => 1,
            '2', '2nd', '2nd semester', 'second', 'second semester' => 2,
            '3', 'summer', 'midyear', 'summer term' => 3,
            default => ctype_digit($raw) ? (int) $raw : null,
        };
    }

    /**
     * All equivalent users.semester string values that match a given subject semester.
     *
     * @return array<int, string>
     */
    public static function semesterUserValues(mixed $semester): array
    {
        $norm = self::normalizeSemesterValue($semester);

        return match ($norm) {
            1 => ['1', '1st', '1st Semester'],
            2 => ['2', '2nd', '2nd Semester'],
            3 => ['3', 'Summer', 'summer'],
            default => [(string) $semester],
        };
    }

    public function matchesStudentProfile(User $student): bool
    {
        if ($this->isFromMis()) {
            return false;
        }

        $subjectSem = self::normalizeSemesterValue($this->semester);
        $studentSem = self::normalizeSemesterValue($student->semester);
        $semesterMatches = ($subjectSem !== null && $studentSem !== null)
            ? $subjectSem === $studentSem
            : (string) $this->semester === (string) $student->semester;

        return !$student->student_registration_pending
            && (string) $this->year_level === (string) $student->year_level
            && $semesterMatches
            && (empty($this->course) || $this->course === $student->course)
            && (empty($this->section) || (!empty($student->section)
                && strcasecmp(trim((string) $this->section), trim((string) $student->section)) === 0));
    }

    /** Match the explicit and profile-based roster without loading every student. */
    public function hasStudent(User $student): bool
    {
        if ($student->role !== 'student' || $student->student_registration_pending) {
            return false;
        }

        if ($this->enrolledStudents()->whereKey($student->id)->exists()) {
            return true;
        }

        return $this->matchesStudentProfile($student);
    }

    /**
     * Get all students for this subject (both explicitly enrolled and implicitly via year level / semester)
     */
    /** @return EloquentCollection<int, User> */
    public function getAllStudents(): EloquentCollection
    {
        $explicit = $this->enrolledStudents()
            ->where('student_registration_pending', false)
            ->where(fn ($q) => $q->where('is_active', true)->orWhereNull('is_active'))
            ->get();

        if ($this->isFromMis()) {
            return $explicit;
        }

        $query = User::where('role', 'student')
            ->where('student_registration_pending', false)
            ->where(fn ($q) => $q->where('is_active', true)->orWhereNull('is_active'))
            ->where('year_level', (string) $this->year_level)
            ->whereIn('semester', self::semesterUserValues($this->semester));

        if (!empty($this->course)) {
            $query->where('course', $this->course);
        }

        if (!empty($this->section)) {
            $query->whereRaw('LOWER(TRIM(section)) = ?', [mb_strtolower(trim((string) $this->section))]);
        }

        $implicit = $query->get();

        return $explicit->merge($implicit)->unique('id')->values();
    }

    /**
     * The students who can be marked absent on this date: only those who see this class on their own schedule.
     * Follows the same rules as StudentScheduleService, which builds that schedule.
     *
     * @return EloquentCollection<int, User>
     */
    public function studentsExpectedOn(CarbonInterface $date): EloquentCollection
    {
        if (!$this->runsOn($date)) {
            return new EloquentCollection();
        }

        $students = $this->getAllStudents();
        if ($students->isEmpty()) {
            return $students;
        }

        $enrolled = \Illuminate\Support\Facades\DB::table('enrollments')
            ->where('subject_id', $this->id)
            ->pluck('user_id')
            ->flip();
        $slots = ClassSchedule::with('section.course')->where('subject_id', $this->id)->get();

        if ($slots->isEmpty()) {
            // Without any class time, only students placed in the class by name were expected.
            return $this->schedules()->exists()
                ? $students
                : $students->filter(fn (User $student): bool => $enrolled->has($student->id))->values();
        }

        $oneSection = $slots->pluck('section_id')->filter()->unique()->count() === 1;

        return $students->filter(fn (User $student): bool => ($oneSection && $enrolled->has($student->id))
            || $slots->contains(fn (ClassSchedule $slot): bool => $slot->isForSectionOf($student)))->values();
    }

    // Accessor to get days as a string (for backward compatibility)
   public function getDaysAttribute(): string
{
    $dayOrder = [
        'Monday'    => 1,
        'Tuesday'   => 2,
        'Wednesday' => 3,
        'Thursday'  => 4,
        'Friday'    => 5,
        'Saturday'  => 6,
        'Sunday'    => 7,
    ];

    $letter = [
        'Monday'    => 'M',
        'Tuesday'   => 'T',
        'Wednesday' => 'W',
        'Thursday'  => 'TH',
        'Friday'    => 'F',
        'Saturday'  => 'S',
        'Sunday'    => 'SUN',
    ];

    if (!$this->relationLoaded('schedules')) {
        $this->load('schedules');
    }

    return $this->schedules
        ->pluck('day')
        ->unique()
        ->values()
        ->sortBy(fn(string $d) => $dayOrder[$d] ?? 99)
        ->values()
        ->map(fn(string $d) => $letter[$d] ?? '')
        ->filter()
        ->implode('');
}

    // Accessor for start_time (get the earliest start time)
    public function getStartTimeAttribute()
    {
        return $this->schedules->min('start_time');
    }

    // Accessor for end_time (get the latest end time)
    public function getEndTimeAttribute()
    {
        return $this->schedules->max('end_time');
    }
}
