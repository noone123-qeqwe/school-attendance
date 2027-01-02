<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use App\Models\Attendance;
use App\Models\Warning;
use App\Models\User;
use App\View\Composers\SidebarComposer;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;

class CheckEarlyWarnings extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'attendance:check-warnings';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Check for chronic absenteeism (3+ unexcused absences/lates in 30 days) and flag students.';

    /**
     * Execute the console command.
     */
    public function handle()
    {
        $this->info('Starting early warning checks...');
        
        $thirtyDaysAgo = now('Asia/Manila')->subDays(30)->toDateString();

        // Get counts of unexcused absences/lates/escapes per active approved student per subject
        $flaggedRecords = Attendance::query()
            ->join('users', 'attendances.user_id', '=', 'users.id')
            ->where('users.role', 'student')
            ->where('users.student_registration_pending', false)
            ->where(fn ($q) => $q->where('users.is_active', true)->orWhereNull('users.is_active'))
            ->whereNull('users.deleted_at')
            ->selectRaw('attendances.user_id, attendances.subject_code, COUNT(*) as infractions')
            ->whereIn('attendances.status', ['Absent', 'Late', 'Escaped'])
            ->where(fn ($q) => $q->where('attendances.excused', false)->orWhereNull('attendances.excused'))
            ->where('attendances.date', '>=', $thirtyDaysAgo)
            ->groupBy('attendances.user_id', 'attendances.subject_code')
            ->havingRaw('COUNT(*) >= 3')
            ->get();

        $count = 0;

        $usersById = collect();
        $flaggedUserIds = $flaggedRecords->pluck('user_id')->map(static fn ($id): int => (int) $id)->unique()->values()->all();
        foreach (array_chunk($flaggedUserIds, 500) as $idChunk) {
            $usersById = $usersById->union(User::whereIn('id', $idChunk)->get()->keyBy('id'));
        }

        foreach ($flaggedRecords as $record) {
            $user = $usersById->get((int) $record->user_id);
            if (!$user || !$user->isStudent() || !$user->isActive() || $user->student_registration_pending) {
                continue;
            }

            $created = DB::transaction(function () use ($record, $thirtyDaysAgo): bool {
                User::whereKey($record->user_id)->lockForUpdate()->first();

                // Check if a chronic absenteeism warning already exists for this user/subject in the last 30 days
                $recentWarning = Warning::where('user_id', $record->user_id)
                    ->where('subject_code', $record->subject_code)
                    ->where('type', 'chronic_absenteeism')
                    ->where('created_at', '>=', $thirtyDaysAgo)
                    ->lockForUpdate()
                    ->exists();

                if ($recentWarning) {
                    return false;
                }

                Warning::create([
                    'user_id' => $record->user_id,
                    'subject_code' => $record->subject_code,
                    'type' => 'chronic_absenteeism',
                    'message' => "Chronic absenteeism detected: {$record->infractions} unexcused absences/lates in the last 30 days.",
                    'sent_by' => null,
                ]);

                return true;
            }, 3);

            if (!$created) {
                continue;
            }

            SidebarComposer::forgetStudentCache((int) $user->id);

            // Log the activity using Spatie Activitylog
            activity()
                ->performedOn($user)
                ->withProperties([
                    'subject_code' => $record->subject_code,
                    'infractions' => $record->infractions,
                    'type' => 'early_warning_flag',
                ])
                ->log("Flagged for chronic absenteeism in {$record->subject_code}");

            $count++;
        }

        $this->info("Completed. Generated {$count} new early warnings.");
    }
}
