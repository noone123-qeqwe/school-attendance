<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\Subject;
use App\Models\Announcement;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class SearchController extends Controller
{
    public function index(Request $request)
    {
        $rawQ = $request->input('q', $request->input('query', ''));
        $q = is_string($rawQ) ? mb_substr(trim($rawQ), 0, 100) : '';
        $isFullAdmin = Auth::user()?->canMutateAsAdmin() ?? false;

        if ($q === '') {
            $users = collect();
            $subjects = collect();
            $announcements = collect();
        } else {
            $escaped = addcslashes($q, '%_\\');
            $like = "%{$escaped}%";

            $userQuery = User::query()
                ->where(fn ($active) => $active->where('is_active', true)->orWhereNull('is_active'))
                ->where(function ($sub) use ($like) {
                    $sub->whereLike('name', $like, caseSensitive: false)
                        ->orWhereLike('email', $like, caseSensitive: false)
                        ->orWhereLike('student_number', $like, caseSensitive: false)
                        ->orWhereLike('employee_id', $like, caseSensitive: false);
                });

            if (!$isFullAdmin) {
                $userQuery->where('role', '!=', 'admin');
            }

            $users = $userQuery
                ->limit(15)
                ->get(['id', 'name', 'email', 'role', 'student_number', 'employee_id']);

            $subjects = Subject::query()
                ->where(function ($sub) use ($like) {
                    $sub->whereLike('name', $like, caseSensitive: false)
                        ->orWhereLike('code', $like, caseSensitive: false);
                })
                ->limit(15)
                ->get(['id', 'name', 'code', 'year_level', 'semester']);

            $announcements = Announcement::query()
                ->where(function ($sub) use ($like) {
                    $sub->whereLike('title', $like, caseSensitive: false)
                        ->orWhereLike('content', $like, caseSensitive: false);
                })
                ->limit(10)
                ->get(['id', 'title', 'target_audience', 'created_at']);
        }

        if ($request->wantsJson() || $request->ajax()) {
            return response()->json([
                'users' => $users->map(static fn (User $u) => [
                    'id' => $u->id,
                    'name' => $u->name,
                    'email' => $u->email,
                    'role' => $u->role,
                    'student_number' => $u->student_number,
                    'employee_id' => $u->employee_id,
                ])->values(),
                'subjects' => $subjects->map(static fn (Subject $s) => [
                    'id' => $s->id,
                    'name' => $s->name,
                    'code' => $s->code,
                    'year_level' => $s->year_level,
                    'semester' => $s->semester,
                ])->values(),
                'announcements' => $announcements->map(static fn (Announcement $a) => [
                    'id' => $a->id,
                    'title' => $a->title,
                    'target_audience' => $a->target_audience,
                    'created_at' => $a->created_at?->toIso8601String(),
                ])->values(),
            ], 200, ['Cache-Control' => 'private, no-store']);
        }

        return response()
            ->view('admin.search', compact('q', 'users', 'subjects', 'announcements'))
            ->header('Cache-Control', 'private, no-store');
    }
}
