<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Announcement;
use App\Services\AnalyticsService;
use App\Services\AnnouncementNotificationService;
use App\View\Composers\SidebarComposer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Throwable;

class AnnouncementController extends Controller
{
    private const SCOPED_AUDIENCES = ['Subject', 'Department', 'Course', 'Section'];

    public function index(Request $request)
    {
        $filters = $request->validate([
            'search' => 'nullable|string|max:100',
            'audience' => 'nullable|in:all,student,teacher,parent,class,subject,department,course,section',
        ]);

        $query = Announcement::with('author')->latest();

        if (($search = trim($filters['search'] ?? '')) !== '') {
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search);
            $query->where(function ($q) use ($escaped) {
                $q->whereLike('title', "%{$escaped}%", caseSensitive: false)
                    ->orWhereLike('content', "%{$escaped}%", caseSensitive: false);
            });
        }

        if (($filters['audience'] ?? null) === 'class') {
            $query->whereIn('target_audience', self::SCOPED_AUDIENCES);
        } elseif (!empty($filters['audience'])) {
            $audience = match (strtolower($filters['audience'])) {
                'all' => 'All',
                'student' => 'Student',
                'teacher' => 'Teacher',
                'parent' => 'Parent',
                'subject' => 'Subject',
                'department' => 'Department',
                'course' => 'Course',
                'section' => 'Section',
                default => null,
            };
            if ($audience !== null) {
                $query->where('target_audience', $audience);
            }
        }

        $announcements = $query->paginate(10)->withQueryString();

        $counts = Announcement::query()->toBase()->selectRaw('target_audience, COUNT(*) as total')->groupBy('target_audience')->pluck('total', 'target_audience')->map(fn ($total) => (int) $total);
        $stats = [
            'total' => $counts->sum(),
            'all' => $counts->get('All', 0),
            'student' => $counts->get('Student', 0),
            'teacher' => $counts->get('Teacher', 0),
            'parent' => $counts->get('Parent', 0),
            'class' => $counts->only(self::SCOPED_AUDIENCES)->sum(),
        ];

        return view('admin.announcements.index', compact('announcements', 'stats'));
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'title' => 'required|string|max:255',
            'content' => 'required|string|max:5000',
            'target_role' => 'nullable|string|in:all,student,teacher,parent',
        ]);

        $audience = match (strtolower($validated['target_role'] ?? 'all')) {
            'student' => 'Student',
            'teacher' => 'Teacher',
            'parent' => 'Parent',
            default => 'All',
        };

        $announcement = Announcement::create([
            'title' => trim($validated['title']),
            'content' => trim($validated['content']),
            'target_audience' => $audience,
            'target_id' => null,
            'author_id' => Auth::id(),
            'scheduled_for' => now(),
        ]);

        try {
            app(AnnouncementNotificationService::class)->dispatch((int) $announcement->id);
        } catch (Throwable $exception) {
            Log::warning('Announcement was saved but could not be sent to notification inboxes.', [
                'announcement_id' => $announcement->id,
                'exception' => $exception->getMessage(),
            ]);
        }

        AnalyticsService::forgetCalendarCache();
        SidebarComposer::forgetAllAdminCaches();

        activity('announcements')
            ->causedBy(Auth::user())
            ->performedOn($announcement)
            ->withProperties(['target_audience' => $audience])
            ->log("Published announcement '{$announcement->title}'");

        return redirect()->route('admin.announcements.index')->with('success', 'Announcement broadcasted successfully.');
    }

    public function update(Request $request, Announcement $announcement)
    {
        $validated = $request->validate([
            'title' => 'required|string|max:255',
            'content' => 'required|string|max:5000',
            'target_role' => 'nullable|string|in:all,student,teacher,parent,keep_scoped',
        ]);

        $requestedRole = strtolower((string) ($validated['target_role'] ?? ''));
        $isScoped = in_array((string) $announcement->target_audience, self::SCOPED_AUDIENCES, true);

        if ($isScoped && ($requestedRole === '' || $requestedRole === 'keep_scoped')) {
            $audience = $announcement->target_audience;
            $targetId = $announcement->target_id;
        } else {
            $audience = match ($requestedRole) {
                'student' => 'Student',
                'teacher' => 'Teacher',
                'parent' => 'Parent',
                default => 'All',
            };
            $targetId = null;
        }

        $announcement->update([
            'title' => trim($validated['title']),
            'content' => trim($validated['content']),
            'target_audience' => $audience,
            'target_id' => $targetId,
        ]);

        try {
            app(AnnouncementNotificationService::class)->syncAfterEdit((int) $announcement->id);
        } catch (Throwable $exception) {
            Log::warning('Announcement was updated but its notification inbox entries could not be synchronized.', [
                'announcement_id' => $announcement->id,
                'exception' => $exception->getMessage(),
            ]);
        }

        AnalyticsService::forgetCalendarCache();
        SidebarComposer::forgetAllAdminCaches();

        activity('announcements')
            ->causedBy(Auth::user())
            ->performedOn($announcement)
            ->withProperties(['target_audience' => $audience, 'target_id' => $targetId])
            ->log("Updated announcement '{$announcement->title}'");

        return redirect()->route('admin.announcements.index')->with('success', 'Announcement updated successfully.');
    }

    public function destroy(Announcement $announcement)
    {
        $title = $announcement->title;
        $id = $announcement->id;
        app(AnnouncementNotificationService::class)->archive((int) $announcement->id);
        $announcement->delete();

        AnalyticsService::forgetCalendarCache();
        SidebarComposer::forgetAllAdminCaches();

        activity('announcements')
            ->causedBy(Auth::user())
            ->withProperties(['announcement_id' => $id])
            ->log("Deleted announcement '{$title}'");

        return redirect()->route('admin.announcements.index')->with('success', 'Announcement deleted successfully.');
    }
}
