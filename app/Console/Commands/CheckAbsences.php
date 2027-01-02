<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

class CheckAbsences extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'attendance:check-absences';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Checks for students hitting absence thresholds and sends automated warnings.';

    /**
     * Execute the console command.
     */
    public function handle()
    {
        $this->info('Checking absences for today...');
        $today = now('Asia/Manila')->toDateString();

        // Get all unexcused absences/escapes that occurred today
        $todaysAbsences = \App\Models\Attendance::whereIn('status', ['Absent', 'Escaped'])
            ->where(fn ($q) => $q->where('excused', false)->orWhereNull('excused'))
            ->where('date', $today)
            ->with(['user', 'subject'])
            ->get();

        $eligible = [];
        $studentIds = [];
        $subjectCodes = [];

        foreach ($todaysAbsences as $absence) {
            $student = $absence->user;
            $subject = $absence->subject;

            if (
                !$student
                || !$subject
                || !$student->isStudent()
                || !$student->isActive()
                || $student->student_registration_pending
                || empty($student->email)
            ) {
                continue;
            }

            $prefs = is_array($student->notification_preferences) ? $student->notification_preferences : [];
            if (($prefs['email_notifications'] ?? $prefs['email'] ?? true) === false) {
                continue;
            }

            $eligible[] = [$student, $subject];
            $studentIds[(int) $student->id] = (int) $student->id;
            $subjectCodes[(string) $subject->code] = (string) $subject->code;
        }

        $countsByPair = [];
        if ($eligible !== []) {
            $subjectCodeList = array_values($subjectCodes);
            foreach (array_chunk(array_values($studentIds), 500) as $idChunk) {
                $rows = \App\Models\Attendance::query()
                    ->whereIn('user_id', $idChunk)
                    ->whereIn('subject_code', $subjectCodeList)
                    ->whereIn('status', ['Absent', 'Escaped'])
                    ->where(fn ($q) => $q->where('excused', false)->orWhereNull('excused'))
                    ->selectRaw('user_id, subject_code, COUNT(*) as cnt')
                    ->groupBy('user_id', 'subject_code')
                    ->toBase()
                    ->get();

                foreach ($rows as $row) {
                    $countsByPair[((int) $row->user_id) . '|' . (string) $row->subject_code] = (int) $row->cnt;
                }
            }
        }

        $emailsSent = 0;

        foreach ($eligible as [$student, $subject]) {
            // Count total unexcused absences/escapes for this student in this subject
            $totalAbsences = $countsByPair[((int) $student->id) . '|' . (string) $subject->code] ?? 0;

            // Thresholds: Warning at 3, Critical at 5
            if ($totalAbsences === 3 || $totalAbsences === 5) {
                $dedupeKey = "absence_threshold_email:{$student->id}:{$subject->code}:{$totalAbsences}";
                if (!\Illuminate\Support\Facades\Cache::add($dedupeKey, true, now()->addDays(30))) {
                    continue;
                }

                try {
                    \Illuminate\Support\Facades\Mail::to($student->email)
                        ->send(new \App\Mail\AbsenceWarning($student, $subject, $totalAbsences));

                    $this->line("Sent warning to {$student->email} for {$subject->code} ({$totalAbsences} absences).");
                    $emailsSent++;
                } catch (\Throwable $e) {
                    \Illuminate\Support\Facades\Cache::forget($dedupeKey);
                    \Illuminate\Support\Facades\Log::warning('CheckAbsences email dispatch failed', [
                        'student_id' => $student->id,
                        'subject_code' => $subject->code,
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        }

        $this->info("Completed. Sent {$emailsSent} warnings.");
    }
}
