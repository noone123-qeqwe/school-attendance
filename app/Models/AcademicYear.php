<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AcademicYear extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'semester',
        'start_date',
        'end_date',
        'is_current'
    ];

    protected $casts = [
        'semester' => 'integer',
        'start_date' => 'date',
        'end_date' => 'date',
        'is_current' => 'boolean'
    ];

    public function getSemesterLabelAttribute(): string
    {
        return self::semesterName($this->semester) ?? "Semester {$this->semester}";
    }

    /** "1st Semester", "2nd Semester" or "Summer Term"; null when no real term is set. */
    public static function semesterName(mixed $semester): ?string
    {
        return match (Subject::normalizeSemesterValue($semester)) {
            1 => '1st Semester',
            2 => '2nd Semester',
            3 => 'Summer Term',
            default => null,
        };
    }

    private const CURRENT_ID_CACHE_KEY = 'academic_year:current_id:v1';

    protected static function booted(): void
    {
        static::saved(static fn () => \Illuminate\Support\Facades\Cache::forget(self::CURRENT_ID_CACHE_KEY));
        static::deleted(static fn () => \Illuminate\Support\Facades\Cache::forget(self::CURRENT_ID_CACHE_KEY));
    }

    public function scopeCurrent($query)
    {
        return $query->where('is_current', true);
    }

    public static function current(): ?self
    {
        return static::where('is_current', true)->first();
    }

    public static function currentId(): ?int
    {
        if (app()->runningUnitTests()) {
            $id = static::where('is_current', true)->value('id');
            return $id !== null ? (int) $id : null;
        }

        $cached = \Illuminate\Support\Facades\Cache::remember(
            self::CURRENT_ID_CACHE_KEY,
            300,
            static function (): int {
                $id = static::where('is_current', true)->value('id');
                return $id !== null ? (int) $id : 0;
            }
        );

        return $cached > 0 ? $cached : null;
    }

    /**
     * The term for a class added by hand: the current term if the semester matches, or else
     * the next term of that semester. Null when there is none, and the class then has no term.
     */
    public static function forNewClass(int $semester): ?self
    {
        $current = static::current();
        if ($current === null || $current->semester === $semester) {
            return $current;
        }

        return static::where('semester', $semester)
            ->whereDate('end_date', '>=', now('Asia/Manila')->toDateString())
            ->orderBy('start_date')
            ->first();
    }

    /** @return HasMany<Attendance, $this> */
    public function attendances(): HasMany
    {
        return $this->hasMany(Attendance::class);
    }
}
