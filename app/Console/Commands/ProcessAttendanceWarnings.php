<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Models\User;
use App\Models\Setting;
use App\Models\Warning;
use App\Models\Notification;
use App\Models\Attendance;
use Carbon\Carbon;

class ProcessAttendanceWarnings extends Command
{
    protected $signature = 'attendance:warnings';
    protected $description = 'Process automated disciplinary workflows for students with excessive absences.';

    public function handle()
    {
        $threshold = max(1, (int) (Setting::where('key', 'warning_threshold')->value('value') ?? 3));

        User::where('role', 'student')
            ->where(fn ($q) => $q->where('is_active', true)->orWhereNull('is_active'))
            ->where('student_registration_pending', false)
            ->with('parents')
            ->chunkById(200, function ($students) use ($threshold) {
                foreach ($students as $student) {
                    // Count unexcused absences and escapes
                    $absences = Attendance::where('user_id', $student->id)
                        ->whereIn('status', ['Absent', 'Escaped'])
                        ->where(fn ($q) => $q->where('excused', false)->orWhereNull('excused'))
                        ->count();

                    if ($absences >= $threshold) {
                        // Check if warning already sent recently (within 30 days to avoid spamming)
                        $recentWarning = Warning::where('user_id', $student->id)
                            ->where('type', 'system_absence_threshold')
                            ->where('created_at', '>=', Carbon::now()->subDays(30))
                            ->exists();

                        if (!$recentWarning) {
                            try {
                                Warning::create([
                                    'user_id' => $student->id,
                                    'subject_code' => 'General',
                                    'type' => 'system_absence_threshold',
                                    'message' => "Automated System Warning: You have reached {$absences} unexcused absences. Please contact the counselor.",
                                    'sent_by' => null,
                                ]);
                            } catch (\Illuminate\Database\QueryException) {
                                continue;
                            }

                            Notification::create([
                                'user_id' => $student->id,
                                'sent_by' => null,
                                'subject_code' => 'General',
                                'message' => "Critical Absence Warning: You have reached {$absences} unexcused absences.",
                                'type' => 'warning_3',
                                'is_read' => false,
                            ]);
                            \App\View\Composers\SidebarComposer::forgetStudentCache((int) $student->id);

                            // Notify active, opted-in parents
                            foreach ($student->parents as $parent) {
                                if (!$parent->isActive()) {
                                    continue;
                                }
                                $prefs = is_array($parent->notification_preferences) ? $parent->notification_preferences : [];
                                if (($prefs['push_notifications'] ?? $prefs['in_app'] ?? true) === false) {
                                    continue;
                                }
                                Notification::create([
                                    'user_id' => $parent->id,
                                    'related_user_id' => $student->id,
                                    'sent_by' => null,
                                    'subject_code' => 'General',
                                    'message' => "Critical Absence Warning - {$student->name}: Your child {$student->name} has reached {$absences} unexcused absences.",
                                    'type' => 'warning_3',
                                    'is_read' => false,
                                ]);
                                \App\View\Composers\SidebarComposer::forgetParentCache((int) $parent->id);
                            }
                        }
                    }
                }
            });

        $this->info("Attendance warnings processed successfully.");
    }
}
