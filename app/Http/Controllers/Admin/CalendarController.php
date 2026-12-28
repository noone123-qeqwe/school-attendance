<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Models\EventRescheduleLog;
use App\Models\Holiday;
use App\Models\Notification;
use App\Services\AnalyticsService;
use App\Services\CalendarService;
use App\View\Composers\SidebarComposer;
use Carbon\Carbon;
use DateTimeImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CalendarController extends Controller
{
    private const HOLIDAY_TYPES = ['national', 'local', 'school', 'no_class'];

    private const EVENT_TYPES = ['class', 'exam', 'meeting', 'school_event', 'holiday'];

    /**
     * Admin calendar view (Holiday & Events Calendar).
     */
    public function index(Request $request, AnalyticsService $analyticsService)
    {
        $rawYear = $request->input('hcal_year', $request->input('year', now()->year));
        $rawMonth = $request->input('hcal_month', $request->input('month', now()->month));

        $calYear = is_numeric($rawYear) ? (int) $rawYear : now()->year;
        $calMonth = is_numeric($rawMonth) ? (int) $rawMonth : now()->month;

        if ($calYear < 2000 || $calYear > 2100) {
            $calYear = now()->year;
        }
        if ($calMonth < 1 || $calMonth > 12) {
            $calMonth = now()->month;
        }

        // Get Holiday & Events calendar data
        $dashData = $analyticsService->getHolidayCalendarData($calYear, $calMonth);
        $hcalEventsMap = $dashData['hcalEventsMap'] ?? [];
        $hcalUpcoming = $dashData['hcalUpcoming'] ?? collect();

        return view('admin.calendar', compact(
            'calYear', 'calMonth', 'hcalEventsMap', 'hcalUpcoming'
        ));
    }

    /**
     * JSON feed for FullCalendar.
     */
    public function data(Request $request, CalendarService $calendarService)
    {
        $validated = $request->validate([
            'start' => 'nullable|date',
            'end' => 'nullable|date',
        ]);

        if (!empty($validated['start']) && !empty($validated['end'])) {
            $start = Carbon::parse($validated['start']);
            $end = Carbon::parse($validated['end']);
            if ($end->lt($start) || $start->diffInDays($end) > 400) {
                return response()->json([
                    'message' => 'Date range must be valid and cannot exceed 400 days.',
                ], 422);
            }
        }

        return response()->json(
            $calendarService->getEventsForUser(
                Auth::user(),
                $validated['start'] ?? null,
                $validated['end'] ?? null
            )
        )->header('Cache-Control', 'private, no-store');
    }

    /**
     * Create any event type including holiday.
     */
    public function store(Request $request)
    {
        $rawType = $request->input('type', 'school_event');
        $type = is_scalar($rawType) ? (string) $rawType : 'school_event';
        $this->authorize('create', [Event::class, $type]);

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'type' => 'required|in:class,exam,meeting,school_event,holiday,national,local,school,no_class',
            'date' => 'required|date',
            'end_date' => 'nullable|date|after_or_equal:date',
            'start_time' => 'nullable|string|max:8',
            'end_time' => 'nullable|string|max:8',
            'location' => 'nullable|string|max:255',
            'description' => 'nullable|string|max:5000',
        ], ['end_date.after_or_equal' => 'The last day must be on or after the first day.']);

        $cleanDate = Carbon::parse($validated['date'])->format('Y-m-d');
        $cleanName = trim($validated['name']);
        $cleanDescription = isset($validated['description']) ? trim($validated['description']) : null;

        $lastDate = !empty($validated['end_date']) ? Carbon::parse($validated['end_date'])->format('Y-m-d') : $cleanDate;
        if ($lastDate !== $cleanDate) {
            if (!in_array($validated['type'], self::HOLIDAY_TYPES, true)) {
                throw ValidationException::withMessages(['end_date' => 'Only a holiday or a "No Classes" break can cover several days.']);
            }

            return $this->storeBreak($request, $cleanName, $cleanDescription, $validated['type'], $cleanDate, $lastDate);
        }

        if (in_array($validated['type'], self::HOLIDAY_TYPES, true)) {
            $holiday = DB::transaction(function () use ($cleanDate, $cleanName, $cleanDescription, $validated) {
                $existing = Holiday::where('date', $cleanDate)->lockForUpdate()->first();
                if ($existing) {
                    throw ValidationException::withMessages([
                        'date' => 'A holiday is already scheduled on that date. Please edit the existing holiday instead.',
                    ]);
                }

                $holiday = Holiday::create([
                    'date' => $cleanDate,
                    'name' => $cleanName,
                    'description' => $cleanDescription,
                    'type' => $validated['type'],
                    'is_active' => true,
                    'created_by' => Auth::id(),
                ]);

                activity('calendar')
                    ->causedBy(Auth::user())
                    ->performedOn($holiday)
                    ->withProperties(['date' => $cleanDate, 'type' => $validated['type']])
                    ->log("Saved calendar holiday '{$holiday->name}'");

                return $holiday;
            });

            AnalyticsService::forgetCalendarCache();

            if ($request->wantsJson() || $request->ajax()) {
                return response()->json(['success' => true, 'holiday' => $holiday], 200, ['Cache-Control' => 'private, no-store']);
            }
            return back()->with('success', 'Holiday saved successfully!');
        }

        [$startTime, $endTime] = $this->resolveEventTimeRange(
            $validated['type'],
            $validated['start_time'] ?? null,
            $validated['end_time'] ?? null
        );

        $event = DB::transaction(function () use ($cleanDate, $cleanName, $cleanDescription, $validated, $startTime, $endTime) {
            $event = Event::create([
                'name' => $cleanName,
                'description' => $cleanDescription,
                'type' => $validated['type'],
                'date' => $cleanDate,
                'start_time' => $startTime,
                'end_time' => $endTime,
                'location' => $validated['type'] === 'holiday' ? null : (isset($validated['location']) ? trim($validated['location']) : null),
                'status' => 'scheduled',
                'created_by' => Auth::id(),
                'organizer_id' => $validated['type'] === 'meeting' ? Auth::id() : null,
            ]);

            activity('calendar')
                ->causedBy(Auth::user())
                ->performedOn($event)
                ->withProperties(['date' => $cleanDate, 'type' => $validated['type']])
                ->log("Created calendar event '{$event->name}'");

            return $event;
        });

        AnalyticsService::forgetCalendarCache();

        if ($request->wantsJson() || $request->ajax()) {
            return response()->json(['success' => true, 'event' => $event], 200, ['Cache-Control' => 'private, no-store']);
        }
        return back()->with('success', 'Event saved successfully!');
    }

    /** Save one entry for each day of a break. Days that already have a holiday keep it. */
    private function storeBreak(Request $request, string $name, ?string $description, string $type, string $first, string $last)
    {
        $days = collect(\Carbon\CarbonPeriod::create($first, $last))->map(fn ($day) => $day->format('Y-m-d'));
        if ($days->count() > Holiday::MAX_BREAK_DAYS) {
            throw ValidationException::withMessages(['end_date' => 'A break can be at most ' . Holiday::MAX_BREAK_DAYS . ' days. Please check the dates.']);
        }

        $added = DB::transaction(function () use ($days, $name, $description, $type, $first, $last) {
            $taken = Holiday::whereBetween('date', [$first, $last])->lockForUpdate()->get()
                ->map(fn (Holiday $holiday) => $holiday->date->format('Y-m-d'));
            $new = $days->diff($taken)->values();
            if ($new->isEmpty()) {
                throw ValidationException::withMessages(['date' => 'Every day in this break already has a holiday.']);
            }

            // One shared time marks these days as one break, so they can be removed together.
            $now = now();
            Holiday::insert($new->map(fn (string $day) => [
                'date' => $day,
                'name' => $name,
                'description' => $description,
                'type' => $type,
                'is_active' => true,
                'created_by' => Auth::id(),
                'created_at' => $now,
                'updated_at' => $now,
            ])->all());

            activity('calendar')
                ->causedBy(Auth::user())
                ->withProperties(['from' => $first, 'to' => $last, 'type' => $type, 'days_added' => $new->count()])
                ->log("Saved calendar break '{$name}'");

            return $new->count();
        });

        AnalyticsService::forgetCalendarCache();

        $kept = $days->count() - $added;
        $message = "{$name} saved: {$added} " . \Illuminate\Support\Str::plural('day', $added) . ' added.'
            . ($kept > 0 ? " {$kept} " . \Illuminate\Support\Str::plural('day', $kept) . ' already had a holiday and stayed the same.' : '')
            . ($first < now('Asia/Manila')->toDateString() ? ' Absences already saved on past days were not changed.' : '');

        if ($request->wantsJson() || $request->ajax()) {
            return response()->json(['success' => true, 'days_added' => $added, 'message' => $message], 200, ['Cache-Control' => 'private, no-store']);
        }
        return back()->with('success', $message);
    }

    /**
     * Edit/reschedule any event or holiday.
     */
    public function update(Request $request, $id)
    {
        if (!ctype_digit((string) $id) || (int) $id <= 0) {
            abort(404);
        }
        $numericId = (int) $id;

        $request->validate([
            'entity_type' => 'nullable|in:event,holiday',
        ]);

        $entityType = $request->input('entity_type');
        $rawTypeInput = $request->input('type');
        $typeInput = is_scalar($rawTypeInput) ? (string) $rawTypeInput : '';
        $event = null;
        $holiday = null;

        if ($entityType === 'holiday') {
            $holiday = Holiday::findOrFail($numericId);
        } elseif ($entityType === 'event') {
            $event = Event::findOrFail($numericId);
        } elseif (in_array($typeInput, self::HOLIDAY_TYPES, true)) {
            $holiday = Holiday::find($numericId);
            if (!$holiday) {
                $event = Event::findOrFail($numericId);
            }
        } else {
            $foundEvent = Event::find($numericId);
            $foundHoliday = Holiday::find($numericId);
            if ($foundEvent && $foundHoliday && !in_array($typeInput, self::EVENT_TYPES, true)) {
                throw ValidationException::withMessages([
                    'entity_type' => 'Please specify whether you are updating an event or a holiday.',
                ]);
            }
            $event = $foundEvent;
            if (!$event) {
                $holiday = $foundHoliday ?? Holiday::findOrFail($numericId);
            }
        }

        if ($holiday !== null) {
            $this->authorize('create', [Event::class, 'holiday']);

            $validated = $request->validate([
                'name' => 'sometimes|required|string|max:255',
                'type' => 'sometimes|required|in:national,local,school,no_class,holiday',
                'date' => 'sometimes|required|date',
                'description' => 'nullable|string|max:5000',
            ]);

            $updatedHoliday = DB::transaction(function () use ($request, $holiday, $validated) {
                $locked = Holiday::whereKey($holiday->id)->lockForUpdate()->firstOrFail();

                $newDate = array_key_exists('date', $validated)
                    ? Carbon::parse($validated['date'])->format('Y-m-d')
                    : $locked->date->format('Y-m-d');

                if (Holiday::where('date', $newDate)->whereKeyNot($locked->id)->exists()) {
                    throw ValidationException::withMessages([
                        'date' => 'Another holiday is already scheduled on that date.',
                    ]);
                }

                $holidayType = isset($validated['type']) && in_array($validated['type'], self::HOLIDAY_TYPES, true)
                    ? $validated['type']
                    : $locked->type;

                $locked->update([
                    'name' => isset($validated['name']) ? trim($validated['name']) : $locked->name,
                    'description' => $request->has('description') ? (isset($validated['description']) ? trim($validated['description']) : null) : $locked->description,
                    'type' => $holidayType,
                    'date' => $newDate,
                ]);

                activity('calendar')
                    ->causedBy(Auth::user())
                    ->performedOn($locked)
                    ->withProperties(['date' => $newDate, 'type' => $holidayType])
                    ->log("Updated calendar holiday '{$locked->name}'");

                return $locked;
            });

            AnalyticsService::forgetCalendarCache();

            if ($request->wantsJson() || $request->ajax()) {
                return response()->json(['success' => true, 'holiday' => $updatedHoliday], 200, ['Cache-Control' => 'private, no-store']);
            }
            return back()->with('success', 'Holiday updated successfully!');
        }

        $this->authorize('update', $event);

        $validated = $request->validate([
            'name' => 'sometimes|required|string|max:255',
            'type' => 'sometimes|required|in:' . implode(',', self::EVENT_TYPES),
            'date' => 'sometimes|required|date',
            'start_time' => 'sometimes|required|string|max:8',
            'end_time' => 'sometimes|required|string|max:8',
            'location' => 'nullable|string|max:255',
            'reschedule_reason' => 'nullable|string|max:1000',
            'description' => 'nullable|string|max:5000',
        ]);

        $normalizedStartInput = null;
        if (array_key_exists('start_time', $validated)) {
            $normalizedStartInput = self::normalizeTime($validated['start_time']);
            if ($normalizedStartInput === null) {
                throw ValidationException::withMessages(['start_time' => 'Start time must be a valid HH:MM time.']);
            }
        }

        $normalizedEndInput = null;
        if (array_key_exists('end_time', $validated)) {
            $normalizedEndInput = self::normalizeTime($validated['end_time']);
            if ($normalizedEndInput === null) {
                throw ValidationException::withMessages(['end_time' => 'End time must be a valid HH:MM time.']);
            }
        }

        try {
            $result = DB::transaction(function () use ($request, $event, $validated, $normalizedStartInput, $normalizedEndInput) {
                $locked = Event::whereKey($event->id)->lockForUpdate()->firstOrFail();

                $existingDate = $locked->date->format('Y-m-d');
                $existingStart = $locked->start_time ? $locked->start_time->format('H:i:s') : '00:00:00';
                $existingEnd = $locked->end_time ? $locked->end_time->format('H:i:s') : '23:59:59';

                $newType = $validated['type'] ?? $locked->type;
                $newDate = array_key_exists('date', $validated)
                    ? Carbon::parse($validated['date'])->format('Y-m-d')
                    : $existingDate;
                $newStart = $newType === 'holiday' ? '00:00:00' : ($normalizedStartInput ?? $existingStart);
                $newEnd = $newType === 'holiday' ? '23:59:59' : ($normalizedEndInput ?? $existingEnd);
                $newLocation = $newType === 'holiday'
                    ? null
                    : ($request->has('location') ? (isset($validated['location']) ? trim($validated['location']) : null) : $locked->location);

                if ($newType !== 'holiday' && $newEnd <= $newStart) {
                    throw ValidationException::withMessages([
                        'end_time' => 'The end time must be after the start time.',
                    ]);
                }

                $timeChanged = ($newDate !== $existingDate)
                    || ($newStart !== $existingStart)
                    || ($newEnd !== $existingEnd);
                $locationChanged = $newLocation !== $locked->location;
                $isReschedule = $timeChanged || $locationChanged;
                $reason = isset($validated['reschedule_reason']) ? trim($validated['reschedule_reason']) : null;

                if ($isReschedule) {
                    EventRescheduleLog::create([
                        'event_id' => $locked->id,
                        'changed_by' => Auth::id(),
                        'old_start' => $existingStart,
                        'old_end' => $existingEnd,
                        'new_start' => $newStart,
                        'new_end' => $newEnd,
                        'old_location' => $locked->location,
                        'new_location' => $newLocation,
                        'reason' => $reason,
                    ]);

                    if ($locked->status !== 'rescheduled') {
                        $locked->original_start = $existingStart;
                        $locked->original_end = $existingEnd;
                        $locked->original_location = $locked->location;
                    }

                    $locked->status = 'rescheduled';
                    $locked->rescheduled_by = Auth::id();
                    $locked->rescheduled_at = now();
                    $locked->reschedule_reason = $reason;
                }

                if (array_key_exists('name', $validated)) {
                    $locked->name = trim($validated['name']);
                }
                if ($request->has('description')) {
                    $locked->description = isset($validated['description']) ? trim($validated['description']) : null;
                }

                $locked->type = $newType;
                $locked->date = Carbon::parse($newDate);
                $locked->start_time = $newStart;
                $locked->end_time = $newEnd;
                $locked->location = $newLocation;
                $locked->save();

                activity('calendar')
                    ->causedBy(Auth::user())
                    ->performedOn($locked)
                    ->withProperties([
                        'date' => $newDate,
                        'start_time' => $newStart,
                        'end_time' => $newEnd,
                        'rescheduled' => $isReschedule,
                    ])
                    ->log("Updated calendar event '{$locked->name}'");

                return [
                    'event' => $locked,
                    'isReschedule' => $isReschedule,
                    'newDate' => $newDate,
                    'newStart' => $newStart,
                    'reason' => $reason,
                ];
            });

            AnalyticsService::forgetCalendarCache();

            if ($result['isReschedule']) {
                $formattedDate = Carbon::parse($result['newDate'])->format('M d, Y');
                $formattedTime = $result['newStart']
                    ? Carbon::parse($result['newStart'])->format('h:i A')
                    : 'All Day';
                $reasonSuffix = filled($result['reason']) ? " Reason: {$result['reason']}" : '';
                $this->notifyActiveAttendees(
                    $result['event'],
                    'calendar_reschedule',
                    "The event '{$result['event']->name}' has been rescheduled to {$formattedDate} at {$formattedTime}.{$reasonSuffix}"
                );
            }

            if ($request->wantsJson() || $request->ajax()) {
                return response()->json(['success' => true, 'event' => $result['event']], 200, ['Cache-Control' => 'private, no-store']);
            }
            return back()->with('success', 'Event updated successfully!');
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            report($e);
            if ($request->wantsJson() || $request->ajax()) {
                return response()->json(['success' => false, 'message' => 'Unable to update event. Please try again.'], 500, ['Cache-Control' => 'private, no-store']);
            }
            return back()->with('error', 'Unable to update event. Please try again.');
        }
    }

    /**
     * Delete/cancel an event or holiday.
     */
    public function destroy(Request $request, $id)
    {
        if (!ctype_digit((string) $id) || (int) $id <= 0) {
            if ($request->wantsJson() || $request->ajax()) {
                return response()->json(['success' => false, 'message' => 'Event not found.'], 404);
            }
            return back()->with('error', 'Event not found.');
        }
        $numericId = (int) $id;

        $request->validate([
            'entity_type' => 'nullable|in:event,holiday',
        ]);

        $entityType = $request->input('entity_type');
        $event = null;
        $holiday = null;

        if ($entityType === 'holiday') {
            $holiday = Holiday::find($numericId);
        } elseif ($entityType === 'event') {
            $event = Event::find($numericId);
        } else {
            $foundEvent = Event::find($numericId);
            $foundHoliday = Holiday::find($numericId);
            if ($foundEvent && $foundHoliday) {
                throw ValidationException::withMessages([
                    'entity_type' => 'Please specify whether you are deleting an event or a holiday.',
                ]);
            }
            $event = $foundEvent;
            if (!$event) {
                $holiday = $foundHoliday;
            }
        }

        if ($holiday !== null) {
            $this->authorize('create', [Event::class, 'holiday']);

            $wholeBreak = $request->boolean('whole_break');
            $removed = DB::transaction(function () use ($holiday, $wholeBreak) {
                $locked = Holiday::whereKey($holiday->id)->lockForUpdate()->first();
                if (!$locked) {
                    return 0;
                }
                $holidayName = $locked->name;
                $holidayDate = $locked->date?->format('Y-m-d');
                $removed = $wholeBreak ? Holiday::sameBreak($locked)->delete() : (int) $locked->delete();

                activity('calendar')
                    ->causedBy(Auth::user())
                    ->withProperties(['holiday_id' => $holiday->id, 'date' => $holidayDate, 'days_removed' => $removed])
                    ->log("Deleted calendar holiday '{$holidayName}'");

                return $removed;
            });

            AnalyticsService::forgetCalendarCache();

            if ($request->wantsJson() || $request->ajax()) {
                return response()->json(['success' => true], 200, ['Cache-Control' => 'private, no-store']);
            }
            return back()->with('success', $removed > 1 ? "Break removed: {$removed} days." : 'Holiday deleted successfully!');
        }

        if (!$event) {
            if ($request->wantsJson() || $request->ajax()) {
                return response()->json(['success' => false, 'message' => 'Event not found.'], 404, ['Cache-Control' => 'private, no-store']);
            }
            return back()->with('error', 'Event not found.');
        }

        $this->authorize('delete', $event);

        $cancelled = DB::transaction(function () use ($event) {
            $locked = Event::whereKey($event->id)->lockForUpdate()->firstOrFail();
            if ($locked->status === 'cancelled') {
                return ['changed' => false, 'event' => $locked];
            }

            $locked->status = 'cancelled';
            $locked->save();

            activity('calendar')
                ->causedBy(Auth::user())
                ->performedOn($locked)
                ->log("Cancelled calendar event '{$locked->name}'");

            return ['changed' => true, 'event' => $locked];
        });

        if ($cancelled['changed']) {
            AnalyticsService::forgetCalendarCache();
            $this->notifyActiveAttendees(
                $cancelled['event'],
                'calendar_cancel',
                "The event '{$cancelled['event']->name}' scheduled for {$cancelled['event']->date->format('M d, Y')} has been cancelled."
            );
        }

        if ($request->wantsJson() || $request->ajax()) {
            return response()->json(['success' => true], 200, ['Cache-Control' => 'private, no-store']);
        }
        return back()->with('success', 'Event cancelled successfully!');
    }

    /**
     * Auto-populate official Philippine national and school holidays.
     */
    public function syncHolidays(Request $request)
    {
        $this->authorize('create', [Event::class, 'holiday']);

        $lock = Cache::lock('holidays:sync', 30);
        if (!$lock->get()) {
            $msg = 'Holiday synchronization is already in progress. Please try again shortly.';
            if ($request->wantsJson() || $request->ajax()) {
                return response()->json(['success' => false, 'message' => $msg], 409);
            }
            return back()->with('info', $msg);
        }

        try {
            Artisan::call('db:seed', [
                '--class' => 'Database\\Seeders\\HolidaySeeder',
                '--force' => true,
            ]);

            AnalyticsService::forgetCalendarCache();

            activity('calendar')
                ->causedBy(Auth::user())
                ->log('Synchronized official Philippine and school holidays');

            if ($request->wantsJson() || $request->ajax()) {
                return response()->json(['success' => true, 'message' => 'Official Philippine & school holidays auto-populated successfully!'], 200, ['Cache-Control' => 'private, no-store']);
            }
            return back()->with('success', 'Official Philippine & school holidays auto-populated successfully!');
        } catch (\Throwable $e) {
            report($e);
            $msg = 'Failed to auto-populate holidays. Please try again.';
            if ($request->wantsJson() || $request->ajax()) {
                return response()->json(['success' => false, 'message' => $msg], 500, ['Cache-Control' => 'private, no-store']);
            }
            return back()->with('error', $msg);
        } finally {
            $lock->release();
        }
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function resolveEventTimeRange(string $type, ?string $rawStart, ?string $rawEnd): array
    {
        if ($type === 'holiday') {
            return ['00:00:00', '23:59:59'];
        }

        $hasStart = filled($rawStart);
        $hasEnd = filled($rawEnd);

        if ($type === 'school_event' && !$hasStart && !$hasEnd) {
            return ['00:00:00', '23:59:59'];
        }

        if (!$hasStart) {
            throw ValidationException::withMessages(['start_time' => 'Start time is required for this event type.']);
        }
        if (!$hasEnd) {
            throw ValidationException::withMessages(['end_time' => 'End time is required for this event type.']);
        }

        $startTime = self::normalizeTime((string) $rawStart);
        if ($startTime === null) {
            throw ValidationException::withMessages(['start_time' => 'Start time must be a valid HH:MM time.']);
        }

        $endTime = self::normalizeTime((string) $rawEnd);
        if ($endTime === null) {
            throw ValidationException::withMessages(['end_time' => 'End time must be a valid HH:MM time.']);
        }

        if ($endTime <= $startTime) {
            throw ValidationException::withMessages(['end_time' => 'The end time must be after the start time.']);
        }

        return [$startTime, $endTime];
    }

    private static function normalizeTime(string $time): ?string
    {
        $trimmed = trim($time);
        foreach (['!H:i', '!H:i:s'] as $format) {
            $parsed = DateTimeImmutable::createFromFormat($format, $trimmed);
            $errors = DateTimeImmutable::getLastErrors();
            if ($parsed !== false && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))) {
                return $parsed->format('H:i:s');
            }
        }

        return null;
    }

    private function notifyActiveAttendees(Event $event, string $type, string $message): void
    {
        $actorId = Auth::id();
        $attendees = $event->attendees()
            ->where(function ($q) {
                $q->where('users.is_active', true)->orWhereNull('users.is_active');
            })
            ->whereNull('users.deleted_at')
            ->get(['users.id', 'users.role', 'users.notification_preferences']);

        if ($attendees->isEmpty()) {
            return;
        }

        $now = now();
        $rows = [];
        foreach ($attendees as $attendee) {
            if ($actorId !== null && (int) $attendee->id === (int) $actorId) {
                continue;
            }
            $prefs = is_array($attendee->notification_preferences) ? $attendee->notification_preferences : [];
            if (($prefs['push_notifications'] ?? $prefs['in_app'] ?? true) === false) {
                continue;
            }
            $rows[] = [
                'user_id' => $attendee->id,
                'sent_by' => $actorId,
                'type' => $type,
                'message' => $message,
                'is_read' => false,
                'created_at' => $now,
                'updated_at' => $now,
            ];

            if ($attendee->role === 'student') {
                SidebarComposer::forgetStudentCache((int) $attendee->id);
            } elseif ($attendee->role === 'teacher') {
                SidebarComposer::forgetTeacherCache((int) $attendee->id);
            } elseif ($attendee->role === 'parent') {
                SidebarComposer::forgetParentCache((int) $attendee->id);
            }
        }

        foreach (array_chunk($rows, 500) as $chunk) {
            Notification::query()->insert($chunk);
        }
    }
}
