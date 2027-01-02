<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Carbon\Carbon;

/**
 * @property string|null $type
 */
class Holiday extends Model
{
    use HasFactory;

    /** Longest break that can be saved at once, so a mistyped year cannot fill the calendar. */
    public const MAX_BREAK_DAYS = 120;

    protected $fillable = [
        'date',
        'name',
        'description',
        'type',
        'is_active',
        'created_by'
    ];

    protected $casts = [
        'date' => 'date:Y-m-d',
        'is_active' => 'boolean'
    ];

    /**
     * Always store date strictly as Y-m-d string.
     */
    public function setDateAttribute($value)
    {
        $this->attributes['date'] = $value ? Carbon::parse($value)->format('Y-m-d') : null;
    }

    // Relationships
    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    // Scopes
    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    public function scopeForDate($query, $date)
    {
        $dateStr = $date instanceof \DateTimeInterface ? $date->format('Y-m-d') : Carbon::parse($date)->format('Y-m-d');
        return $query->where('date', $dateStr);
    }

    public function scopeForMonth($query, $year, $month)
    {
        $monthStart = Carbon::createFromDate((int) $year, (int) $month, 1);

        return $query->whereBetween('date', [
            $monthStart->copy()->startOfMonth()->format('Y-m-d'),
            $monthStart->copy()->endOfMonth()->format('Y-m-d'),
        ]);
    }

    // Helper methods
    public static function isHoliday($date)
    {
        $dateStr = $date instanceof \DateTimeInterface ? $date->format('Y-m-d') : Carbon::parse($date)->format('Y-m-d');
        return self::active()->forDate($dateStr)->exists() ||
               \App\Models\Event::where('type', 'holiday')->where('status', '!=', 'cancelled')->where('date', $dateStr)->exists();
    }

    /** The holiday or break that stops classes on this date, if the school lets holidays stop attendance. */
    public static function closedOn($date): ?self
    {
        return filter_var(Setting::get('auto_holiday', 1), FILTER_VALIDATE_BOOLEAN) ? self::getHoliday($date) : null;
    }

    /** @return array<string, self> every date in the range on which classes stop, by date */
    public static function closedBetween($from, $to): array
    {
        if (!filter_var(Setting::get('auto_holiday', 1), FILTER_VALIDATE_BOOLEAN)) {
            return [];
        }

        $days = [];
        foreach (self::getUpcoming($from, $to) as $holiday) {
            $days[$holiday->date->format('Y-m-d')] ??= $holiday;
        }

        return $days;
    }

    /** Every day saved together with this one, such as one Christmas break. */
    public function scopeSameBreak($query, self $holiday)
    {
        return $query->where('name', $holiday->name)
            ->where('type', $holiday->type)
            ->where('created_by', $holiday->created_by)
            ->where('created_at', $holiday->created_at)
            ->whereBetween('date', [
                $holiday->date->copy()->subDays(self::MAX_BREAK_DAYS)->format('Y-m-d'),
                $holiday->date->copy()->addDays(self::MAX_BREAK_DAYS)->format('Y-m-d'),
            ]);
    }

    public static function getHoliday($date)
    {
        $dateStr = $date instanceof \DateTimeInterface ? $date->format('Y-m-d') : Carbon::parse($date)->format('Y-m-d');
        $holiday = self::active()->forDate($dateStr)->first();
        if ($holiday) return $holiday;

        $event = \App\Models\Event::where('type', 'holiday')->where('status', '!=', 'cancelled')->where('date', $dateStr)->first();
        if ($event) {
            $h = new self([
                'name' => $event->name,
                'description' => $event->description,
                'type' => 'school',
            ]);
            $h->date = $event->date;
            return $h;
        }
        
        return null;
    }

    public static function getUpcoming($startDate, $endDate)
    {
        $startStr = $startDate instanceof \DateTimeInterface ? $startDate->format('Y-m-d') : Carbon::parse($startDate)->format('Y-m-d');
        $endStr = $endDate instanceof \DateTimeInterface ? $endDate->format('Y-m-d') : Carbon::parse($endDate)->format('Y-m-d');

        $request = (!app()->runningUnitTests() && !app()->runningInConsole() && app()->bound('request'))
            ? request()
            : null;
        $memoKey = "holidays_upcoming:{$startStr}:{$endStr}";
        if ($request && $request->attributes->has($memoKey)) {
            return $request->attributes->get($memoKey);
        }

        $holidays = self::active()
            ->whereBetween('date', [$startStr, $endStr])
            ->orderBy('date')
            ->get();
            
        $events = \App\Models\Event::where('type', 'holiday')
            ->where('status', '!=', 'cancelled')
            ->whereBetween('date', [$startStr, $endStr])
            ->orderBy('date')
            ->get()
            ->map(function($e) {
                $h = new self([
                    'name' => $e->name,
                    'description' => $e->description,
                    'type' => 'school',
                ]);
                $h->date = $e->date;
                $h->created_at = $e->created_at;
                return $h;
            });
            
        $result = $holidays->concat($events)
            ->unique(function ($item) {
                $d = $item->date->format('Y-m-d');
                return $d . '_' . strtolower(trim($item->name));
            })
            ->sortBy('date')
            ->values();

        if ($request) {
            $request->attributes->set($memoKey, $result);
        }

        return $result;
    }

    public function getTypeColorAttribute()
    {
        return match($this->type) {
            'national' => '#dc2626', // Red
            'local' => '#d97706',     // Orange
            'school' => '#7c2d12',    // Brown
            'no_class' => '#6366f1',  // Indigo
            default => '#6b7280'      // Gray
        };
    }

    public function getTypeLabelAttribute()
    {
        return match($this->type) {
            'national' => 'National Holiday',
            'local' => 'Local Holiday',
            'school' => 'School Holiday',
            'no_class' => 'No Classes',
            default => 'Holiday'
        };
    }
}
