<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use App\Models\User;
use App\Models\Attendance;
use App\Models\Warning;
use App\Models\Notification;
use App\Models\Setting;
use Carbon\Carbon;

class CheckAttendanceRate extends Command
{
    protected $signature = 'attendance:check-rate';

    protected $description = 'Warn students whose overall attendance rate falls below the configured threshold';

    public function handle()
    {
        $this->info('Checking attendance rates...');

        $threshold = (int) Setting::get('attendance_rate_threshold', 75);
        $warned = 0;

        User::where('role', 'student')
            ->where(fn ($q) => $q->where('is_active', true)->orWhereNull('is_active'))
            ->where('student_registration_pending', false)
            ->chunkById(200, function ($students) use ($threshold, &$warned) {
                foreach ($students as $student) {
                    $total = Attendance::where('user_id', $student->id)->count();
                    if ($total === 0) {
                        continue;
                    }

                    // Credit approved excused records alongside Present and Late attendance
                    $present = Attendance::where('user_id', $student->id)
                        ->where(function ($q) {
                            $q->where('excused', true)
                              ->orWhereIn('status', ['Present', 'Late', 'Excused']);
                        })
                        ->count();

                    $rate = (int) round(($present / $total) * 100);

                    if ($rate < $threshold) {
                        $created = DB::transaction(function () use ($student, $rate, $threshold): bool {
                            User::whereKey($student->id)->lockForUpdate()->first();

                            // Avoid spamming: skip if a rate warning was sent in the last 7 days
                            $recent = Warning::where('user_id', $student->id)
                                ->where('subject_code', 'General')
                                ->where('type', 'Low Attendance Rate')
                                ->where('created_at', '>=', Carbon::now()->subDays(7))
                                ->lockForUpdate()
                                ->exists();

                            if ($recent) {
                                return false;
                            }

                            Warning::create([
                                'user_id'      => $student->id,
                                'subject_code' => 'General',
                                'type'         => 'Low Attendance Rate',
                                'message'      => "Your overall attendance rate is {$rate}%, which is below the required {$threshold}%. Please attend your classes regularly.",
                                'sent_by'      => null,
                            ]);

                            return true;
                        }, 3);

                        if (!$created) {
                            continue;
                        }

                        Notification::create([
                            'user_id'      => $student->id,
                            'sent_by'      => null,
                            'subject_code' => 'General',
                            'message'      => "Low Attendance Rate Warning: Your attendance rate ({$rate}%) is below the required threshold of {$threshold}%. Please attend your classes.",
                            'type'         => 'warning',
                            'is_read'      => false,
                        ]);

                        \App\View\Composers\SidebarComposer::forgetStudentCache((int) $student->id);

                        foreach ($student->parents()->get() as $parent) {
                            if (!$parent->isActive() || !\App\Support\ParentNavigation::allowsInAppNotifications($parent)) {
                                continue;
                            }
                            Notification::create([
                                'user_id'         => $parent->id,
                                'related_user_id' => $student->id,
                                'sent_by'         => null,
                                'subject_code'    => 'General',
                                'message'         => "Low Attendance Rate Alert for {$student->name}: Overall attendance rate ({$rate}%) is below the required {$threshold}% threshold.",
                                'type'            => 'warning',
                                'is_read'         => false,
                            ]);
                            \App\View\Composers\SidebarComposer::forgetParentCache((int) $parent->id);
                        }

                        activity()
                            ->performedOn($student)
                            ->causedByAnonymous()
                            ->log("System generated a low attendance rate warning ({$rate}% < {$threshold}%).");

                        $warned++;
                    }
                }
            });

        $this->info("Done. Warned {$warned} student(s) with attendance rate below {$threshold}%.");
    }
}
