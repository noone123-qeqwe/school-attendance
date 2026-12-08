<?php

namespace App\Http\Controllers\Teacher;

use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Models\User;
use App\Models\EventAttendee;
use App\Models\EventAttendeeGroup;
use App\Models\EventRescheduleLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Carbon\Carbon;

class CalendarController extends Controller
{
    /**
     * Instructor calendar view.
     */
    public function index(Request $request, \App\Services\CalendarService $calendarService)
    {
        $user = Auth::user();

        $nowManila = now('Asia/Manila');
        $year = filter_var($request->query('year'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1900, 'max_range' => 2200]]) ?: $nowManila->year;
        $month = filter_var($request->query('month'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 12]]) ?: $nowManila->month;

        // We also need the teacher's classes for the "Notify all of this class" buttons
        $classes = $user->subjects; // Using the subjects relationship on User

        $monthStart = Carbon::create($year, $month, 1)->startOfMonth()->toDateString();
        $monthEnd = Carbon::create($year, $month, 1)->endOfMonth()->toDateString();
        $initialCalendarEvents = $calendarService->getEventsForUser($user, $monthStart, $monthEnd);

        return view('instructor.calendar', compact('year', 'month', 'classes', 'initialCalendarEvents'));
    }

    /**
     * JSON feed for calendar views.
     */
    public function data(Request $request, \App\Services\CalendarService $calendarService)
    {
        $validated = $request->validate([
            'start' => 'nullable|date',
            'end' => 'nullable|date',
        ]);

        return response()->json(
            $calendarService->getEventsForUser(
                Auth::user(),
                $validated['start'] ?? null,
                $validated['end'] ?? null
            )
        )->header('Cache-Control', 'private, no-store');
    }

    /**
     * Search invitees for the attendee picker.
     */
    public function searchInvitees(Request $request)
    {
        $validated = $request->validate([
            'q' => ['required', 'string', 'min:2', 'max:80'],
            'role' => ['nullable', 'string', 'in:Student,Parent-Guardian,Instructor'],
        ]);

        $q = trim($validated['q']);
        $escaped = addcslashes($q, '%_\\');
        $role = $validated['role'] ?? null;

        $query = User::query()
            ->where('is_active', true)
            ->where('student_registration_pending', false)
            ->where('id', '!=', Auth::id())
            ->whereIn('role', ['student', 'parent', 'teacher'])
            ->where('name', 'like', "%{$escaped}%");

        if ($role === 'Student') {
            $query->where('role', 'student');
        } elseif ($role === 'Parent-Guardian') {
            $query->where('role', 'parent');
        } elseif ($role === 'Instructor') {
            $query->where('role', 'teacher');
        }

        $results = $query->select('id', 'name', 'role', 'profile_image')
                         ->orderBy('name')
                         ->paginate(10);

        return response()->json($results)->header('Cache-Control', 'private, no-store');
    }

    /**
     * Create a meeting event with attendees and bulk groups.
     */
    public function storeMeeting(Request $request)
    {
        $this->authorize('create', [Event::class, 'meeting']);

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'nullable|string|max:2000',
            'date' => 'required|date',
            'start_time' => 'required|date_format:H:i',
            'end_time' => 'required|date_format:H:i|after:start_time',
            'location' => 'nullable|string|max:255',
            'attendee_ids' => 'nullable|array|max:100',
            'attendee_ids.*' => 'integer|exists:users,id',
            'attendee_groups' => 'nullable|array|max:20',
            'attendee_groups.*.group_type' => 'required_with:attendee_groups|string|in:class_students,class_parents,class_instructors',
            'attendee_groups.*.class_id' => 'required_with:attendee_groups|integer|exists:subjects,id',
        ]);

        $attendeeGroups = $validated['attendee_groups'] ?? [];
        $subjectsById = collect();
        if ($attendeeGroups !== []) {
            $groupClassIds = collect($attendeeGroups)
                ->pluck('class_id')
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values()
                ->all();

            $subjectsById = \App\Models\Subject::whereIn('id', $groupClassIds)
                ->where('instructor_id', Auth::id())
                ->get()
                ->keyBy('id');

            if ($subjectsById->count() !== count($groupClassIds)) {
                abort(403, 'You can only invite groups from classes you teach.');
            }
        }

        $manualAttendeeIds = [];
        if (!empty($validated['attendee_ids'])) {
            $manualAttendeeIds = User::whereIn('id', array_map('intval', $validated['attendee_ids']))
                ->where('is_active', true)
                ->where('student_registration_pending', false)
                ->whereIn('role', ['student', 'parent', 'teacher'])
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all();
        }

        DB::beginTransaction();
        try {
            $event = Event::create([
                'name' => $validated['name'],
                'description' => $validated['description'] ?? null,
                'date' => $validated['date'],
                'start_time' => $validated['start_time'],
                'end_time' => $validated['end_time'],
                'type' => 'meeting',
                'status' => 'scheduled',
                'location' => $validated['location'] ?? null,
                'organizer_id' => Auth::id(),
                'created_by' => Auth::id(),
            ]);

            $userIdsToInvite = $manualAttendeeIds;

            // Process bulk groups (already authorized against Auth::id())
            foreach ($attendeeGroups as $group) {
                $type = $group['group_type'];
                $classId = (int) $group['class_id'];

                EventAttendeeGroup::create([
                    'event_id' => $event->id,
                    'group_type' => $type,
                    'class_id' => $classId,
                ]);

                $subject = $subjectsById->get($classId);
                if ($subject) {
                    if ($type === 'class_students') {
                        $students = $subject->getAllStudents()->filter(fn ($s) => $s->isActive());
                        $userIdsToInvite = array_merge($userIdsToInvite, $students->pluck('id')->all());
                    } elseif ($type === 'class_parents') {
                        $students = $subject->getAllStudents()->filter(fn ($s) => $s->isActive());
                        $students->load(['parents' => fn ($pq) => $pq->where(fn ($w) => $w->where('is_active', true)->orWhereNull('is_active'))->select('users.id')]);
                        foreach ($students as $student) {
                            $userIdsToInvite = array_merge($userIdsToInvite, $student->parents->pluck('id')->all());
                        }
                    } elseif ($type === 'class_instructors') {
                        if ($subject->instructor_id) {
                            $userIdsToInvite[] = $subject->instructor_id;
                        }
                    }
                }
            }

            // Deduplicate and insert attendees
            $userIdsToInvite = array_values(array_unique(array_map('intval', $userIdsToInvite)));

            $attendeeData = [];
            foreach ($userIdsToInvite as $uid) {
                $attendeeData[$uid] = ['response' => 'pending'];
            }

            if ($attendeeData !== []) {
                $event->attendees()->syncWithoutDetaching($attendeeData);
            }

            DB::commit();

            // Batch-insert MeetingInviteNotifications for all invitees
            $authId = Auth::id();
            $now = now();
            $inviteMessage = "You have been invited to a meeting: {$event->name} on {$event->date->format('M d, Y')} at {$event->start_time->format('h:i A')}.";
            $notificationsToInsert = [];
            foreach ($userIdsToInvite as $uid) {
                if ((int) $uid !== (int) $authId) {
                    $notificationsToInsert[] = [
                        'user_id' => $uid,
                        'sent_by' => $authId,
                        'type' => 'calendar_invite',
                        'message' => $inviteMessage,
                        'is_read' => false,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }
            }
            if ($notificationsToInsert !== []) {
                \App\Models\Notification::insert($notificationsToInsert);
            }

            return response()->json(['success' => true, 'event' => $event])
                ->header('Cache-Control', 'private, no-store, max-age=0');
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Teacher meeting creation failed.', [
                'teacher_id' => Auth::id(),
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to schedule meeting. Please try again.',
            ], 500);
        }
    }

    /**
     * Reschedule an event (time and/or location).
     */
    public function reschedule(Request $request, Event $event)
    {
        $this->authorize('update', $event);

        $request->validate([
            'date' => 'required_with:start_time|date',
            'start_time' => 'nullable|date_format:H:i',
            'end_time' => 'nullable|date_format:H:i',
            'location' => 'nullable|string|max:255',
            'reschedule_reason' => 'required|string|max:500',
        ]);

        if ($event->status === 'cancelled') {
            return response()->json(['message' => 'Cancelled events cannot be rescheduled.'], 422)
                ->header('Cache-Control', 'private, no-store, max-age=0');
        }

        $newDate = $request->date ? Carbon::parse($request->date)->format('Y-m-d') : $event->date->format('Y-m-d');
        $newStart = $request->filled('start_time')
            ? Carbon::createFromFormat('H:i', (string) $request->start_time)->format('H:i:s')
            : $event->start_time->format('H:i:s');
        $newEnd = $request->filled('end_time')
            ? Carbon::createFromFormat('H:i', (string) $request->end_time)->format('H:i:s')
            : $event->end_time->format('H:i:s');
        $newLocation = $request->has('location') ? $request->location : $event->location;

        if ($newEnd <= $newStart) {
            return response()->json(['message' => 'End time must be after start time.'], 422);
        }

        DB::beginTransaction();
        try {
            $lockedEvent = Event::whereKey($event->id)->lockForUpdate()->firstOrFail();
            if ($lockedEvent->status === 'cancelled') {
                DB::rollBack();
                return response()->json(['message' => 'Cancelled events cannot be rescheduled.'], 422)
                    ->header('Cache-Control', 'private, no-store, max-age=0');
            }

            $timeChanged = ($newDate !== $lockedEvent->date->format('Y-m-d')) ||
                           ($newStart !== $lockedEvent->start_time->format('H:i:s')) ||
                           ($newEnd !== $lockedEvent->end_time->format('H:i:s'));
            $locationChanged = $newLocation !== $lockedEvent->location;

            if (!$timeChanged && !$locationChanged) {
                DB::rollBack();
                return response()->json(['message' => 'No changes provided for reschedule.'], 422);
            }

            // Log the reschedule
            EventRescheduleLog::create([
                'event_id' => $lockedEvent->id,
                'changed_by' => Auth::id(),
                'old_start' => $lockedEvent->start_time,
                'old_end' => $lockedEvent->end_time,
                'new_start' => $newStart,
                'new_end' => $newEnd,
                'old_location' => $lockedEvent->location,
                'new_location' => $newLocation,
                'reason' => $request->reschedule_reason
            ]);

            // If it's the first reschedule, save original fields
            if ($lockedEvent->status !== 'rescheduled') {
                $lockedEvent->original_start = $lockedEvent->start_time;
                $lockedEvent->original_end = $lockedEvent->end_time;
                $lockedEvent->original_location = $lockedEvent->location;
            }

            // Update event
            $lockedEvent->date = Carbon::parse($newDate);
            $lockedEvent->start_time = $newStart;
            $lockedEvent->end_time = $newEnd;
            $lockedEvent->location = $newLocation;
            $lockedEvent->status = 'rescheduled';
            $lockedEvent->rescheduled_by = Auth::id();
            $lockedEvent->rescheduled_at = now();
            $lockedEvent->reschedule_reason = $request->reschedule_reason;
            $lockedEvent->save();
            $event = $lockedEvent;

            DB::commit();

            // Batch-insert EventRescheduledNotifications for all attendees
            $attendees = $event->attendees()->pluck('users.id');
            $formattedDate = Carbon::parse($newDate)->format('M d, Y');
            $formattedTime = $newStart
                ? Carbon::parse((string) $newStart)->format('h:i A')
                : 'All Day';
            $authId = Auth::id();
            $now = now();
            $rescheduleMessage = "The event '{$event->name}' has been rescheduled to {$formattedDate} at {$formattedTime}. Reason: {$request->reschedule_reason}";
            $rescheduleNotifications = [];
            foreach ($attendees as $uid) {
                if ((int) $uid !== (int) $authId) {
                    $rescheduleNotifications[] = [
                        'user_id' => $uid,
                        'sent_by' => $authId,
                        'type' => 'calendar_reschedule',
                        'message' => $rescheduleMessage,
                        'is_read' => false,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }
            }
            if ($rescheduleNotifications !== []) {
                \App\Models\Notification::insert($rescheduleNotifications);
            }

            return response()->json(['success' => true, 'event' => $event])
                ->header('Cache-Control', 'private, no-store, max-age=0');
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Teacher calendar reschedule failed.', [
                'teacher_id' => Auth::id(),
                'event_id' => $event->id,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to reschedule event. Please try again.',
            ], 500);
        }
    }
}
