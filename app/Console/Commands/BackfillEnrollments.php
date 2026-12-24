<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Models\User;
use App\Models\Subject;
use Illuminate\Support\Facades\DB;

class BackfillEnrollments extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'enrollments:backfill';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Backfills the enrollments table based on student and subject fields';

    /**
     * Execute the console command.
     */
    public function handle()
    {
        $this->info('Starting enrollment backfill...');
        
        // Classes from MIS already have their exact student list.
        $subjects = Subject::whereNull('mis_section_no')->get();
        $totalEnrolled = 0;
        
        foreach ($subjects as $subject) {
            $studentsQuery = User::where('role', 'student')
                ->where('student_registration_pending', false)
                ->where(fn ($q) => $q->where('is_active', true)->orWhereNull('is_active'))
                ->where('year_level', (string) $subject->year_level)
                ->whereIn('semester', Subject::semesterUserValues($subject->semester));

            if (!empty($subject->course)) {
                $studentsQuery->where('course', $subject->course);
            }
            if (!empty($subject->section)) {
                $studentsQuery->whereRaw('LOWER(TRIM(section)) = ?', [mb_strtolower(trim((string) $subject->section))]);
            }

            $students = $studentsQuery->get(['id']);

            $enrolledCount = 0;
            $now = now();
            foreach ($students as $student) {
                $inserted = DB::table('enrollments')->insertOrIgnore([
                    'user_id' => $student->id,
                    'subject_id' => $subject->id,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                if ($inserted > 0) {
                    $enrolledCount++;
                    $totalEnrolled++;
                }
            }

            $this->info("Enrolled {$enrolledCount} students in {$subject->code}");
        }
        
        $this->info("Successfully backfilled {$totalEnrolled} total enrollments.");
    }
}
