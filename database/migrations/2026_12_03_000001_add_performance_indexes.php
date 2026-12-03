<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $driver = Schema::getConnection()->getDriverName();
        $existingTables = array_flip(array_map('strtolower', Schema::getTableListing(schemaQualified: false)));

        $grouped = [];
        foreach ($this->indexes() as [$table, $columns, $indexName]) {
            $grouped[$table][] = [$columns, $indexName];
        }

        foreach ($grouped as $table => $specs) {
            if (!isset($existingTables[strtolower($table)]) && !Schema::hasTable($table)) {
                continue;
            }

            $existingColumns = array_flip(array_map('strtolower', Schema::getColumnListing($table)));
            $rawIndexes = Schema::getIndexes($table);
            $existingIndexNames = [];
            $existingColumnSets = [];

            foreach ($rawIndexes as $idx) {
                if (!empty($idx['name'])) {
                    $existingIndexNames[strtolower((string) $idx['name'])] = true;
                }
                if (!empty($idx['columns']) && is_array($idx['columns'])) {
                    $colKey = implode(',', array_map('strtolower', $idx['columns']));
                    $existingColumnSets[$colKey] = true;
                }
            }

            $pending = [];
            foreach ($specs as [$columns, $indexName]) {
                $allColumnsExist = true;
                foreach ($columns as $col) {
                    if (!isset($existingColumns[strtolower($col)])) {
                        $allColumnsExist = false;
                        break;
                    }
                }
                if (!$allColumnsExist) {
                    continue;
                }

                $colKey = implode(',', array_map('strtolower', $columns));
                if (isset($existingIndexNames[strtolower($indexName)]) || isset($existingColumnSets[$colKey])) {
                    continue;
                }

                if ($indexName === 'perf_users_student_cohort_idx' && in_array($driver, ['mysql', 'mariadb'], true)) {
                    $this->createMysqlCohortPrefixIndex();
                    continue;
                }

                $pending[] = [$columns, $indexName];
            }

            if ($pending === []) {
                continue;
            }

            // Batch all missing indexes for this table in one ALTER TABLE when possible
            try {
                Schema::table($table, static function (Blueprint $blueprint) use ($pending): void {
                    foreach ($pending as [$columns, $indexName]) {
                        $blueprint->index($columns, $indexName);
                    }
                });
            } catch (QueryException $exception) {
                // Fallback per-index if a concurrent duplicate index race occurred
                if (!$this->isDuplicateIndexException($exception)) {
                    throw $exception;
                }
                foreach ($pending as [$columns, $indexName]) {
                    try {
                        Schema::table($table, static function (Blueprint $blueprint) use ($columns, $indexName): void {
                            $blueprint->index($columns, $indexName);
                        });
                    } catch (QueryException $inner) {
                        if (!$this->isDuplicateIndexException($inner)) {
                            throw $inner;
                        }
                    }
                }
            }
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        $grouped = [];
        foreach (array_reverse($this->indexes()) as [$table, $_columns, $indexName]) {
            $grouped[$table][] = $indexName;
        }

        foreach ($grouped as $table => $indexNames) {
            if (!Schema::hasTable($table)) {
                continue;
            }
            $existingIndexNames = [];
            foreach (Schema::getIndexes($table) as $idx) {
                if (!empty($idx['name'])) {
                    $existingIndexNames[strtolower((string) $idx['name'])] = true;
                }
            }

            $toDrop = array_values(array_filter(
                $indexNames,
                static fn (string $name): bool => isset($existingIndexNames[strtolower($name)])
            ));

            if ($toDrop === []) {
                continue;
            }

            Schema::table($table, static function (Blueprint $blueprint) use ($toDrop): void {
                foreach ($toDrop as $name) {
                    $blueprint->dropIndex($name);
                }
            });
        }
    }

    private function createMysqlCohortPrefixIndex(): void
    {
        try {
            DB::statement(
                'ALTER TABLE `users` ADD INDEX `perf_users_student_cohort_idx` (`role`(32), `year_level`(32), `semester`(32), `course`(64))'
            );
        } catch (QueryException $exception) {
            if (!$this->isDuplicateIndexException($exception)) {
                throw $exception;
            }
        }
    }

    /**
     * @return list<array{0: string, 1: list<string>, 2: string}>
     */
    private function indexes(): array
    {
        return [
            // users
            ['users', ['employee_id'], 'perf_users_employee_id_idx'],
            ['users', ['role', 'is_active', 'deleted_at'], 'perf_users_role_active_del_idx'],
            ['users', ['role', 'year_level', 'semester', 'course'], 'perf_users_student_cohort_idx'],
            ['users', ['role', 'student_registration_pending', 'deleted_at'], 'perf_users_role_pending_del_idx'],

            // attendances
            ['attendances', ['user_id', 'date'], 'perf_att_user_date_idx'],
            ['attendances', ['subject_code', 'date'], 'perf_att_subj_code_date_idx'],
            ['attendances', ['subject_id', 'date'], 'perf_att_subj_id_date_idx'],
            ['attendances', ['date', 'status'], 'perf_att_date_status_idx'],
            ['attendances', ['subject_code', 'date', 'status'], 'perf_att_subj_date_status_idx'],
            ['attendances', ['user_id', 'status', 'date'], 'perf_att_user_status_date_idx'],
            ['attendances', ['session_id', 'user_id', 'status'], 'perf_att_sess_user_status_idx'],
            ['attendances', ['subject_code', 'created_at'], 'perf_att_subj_created_idx'],
            ['attendances', ['academic_year_id'], 'perf_att_acad_year_idx'],

            // subjects
            ['subjects', ['code'], 'perf_subjects_code_idx'],
            ['subjects', ['instructor_id', 'code'], 'perf_subjects_instr_code_idx'],
            ['subjects', ['year_level', 'semester', 'course'], 'perf_subjects_cohort_idx'],

            // schedules
            ['schedules', ['subject_id', 'day'], 'perf_schedules_subj_day_idx'],
            ['schedules', ['day', 'end_time'], 'perf_schedules_day_end_idx'],

            // class_schedules
            ['class_schedules', ['subject_id', 'day_of_week', 'start_time'], 'perf_csched_subj_day_start_idx'],
            ['class_schedules', ['section_id', 'day_of_week', 'start_time', 'end_time'], 'perf_csched_sec_day_time_idx'],
            ['class_schedules', ['teacher_id', 'day_of_week', 'start_time', 'end_time'], 'perf_csched_tchr_day_time_idx'],

            // excuse_submissions
            ['excuse_submissions', ['user_id', 'status'], 'perf_excuse_user_status_idx'],
            ['excuse_submissions', ['status', 'created_at'], 'perf_excuse_status_created_idx'],
            ['excuse_submissions', ['attendance_id', 'status'], 'perf_excuse_att_status_idx'],

            // attendance_corrections
            ['attendance_corrections', ['attendance_id', 'status'], 'perf_corr_att_status_idx'],
            ['attendance_corrections', ['status', 'created_at'], 'perf_corr_status_created_idx'],
            ['attendance_corrections', ['student_id', 'status'], 'perf_corr_student_status_idx'],

            // notifications
            ['notifications', ['user_id', 'archived_at', 'created_at'], 'perf_notif_user_arch_cr_idx'],
            ['notifications', ['user_id', 'is_read', 'created_at'], 'perf_notif_user_read_cr_idx'],
            ['notifications', ['sent_by', 'created_at'], 'perf_notif_sent_created_idx'],
            ['notifications', ['subject_code', 'created_at'], 'perf_notif_subj_created_idx'],
            ['notifications', ['user_id', 'type', 'subject_code'], 'perf_notif_user_type_subj_idx'],

            // warnings
            ['warnings', ['type', 'created_at'], 'perf_warnings_type_created_idx'],
            ['warnings', ['user_id', 'type', 'created_at'], 'perf_warnings_user_type_cr_idx'],

            // events
            ['events', ['date', 'status', 'type'], 'perf_events_date_stat_type_idx'],
            ['events', ['type', 'status', 'date'], 'perf_events_type_stat_date_idx'],
            ['events', ['organizer_id'], 'perf_events_organizer_idx'],
            ['events', ['class_id'], 'perf_events_class_idx'],

            // event_attendees
            ['event_attendees', ['user_id', 'event_id'], 'perf_ev_att_user_event_idx'],

            // holidays
            ['holidays', ['is_active', 'date'], 'perf_holidays_active_date_idx'],

            // parent_student
            ['parent_student', ['student_id', 'parent_id'], 'perf_ps_student_parent_idx'],

            // enrollments
            ['enrollments', ['subject_id', 'user_id'], 'perf_enroll_subj_user_idx'],

            // parent_notification_reads
            ['parent_notification_reads', ['notification_id', 'parent_id'], 'perf_pnr_notif_parent_idx'],

            // attendance_sessions
            ['attendance_sessions', ['subject_code', 'active', 'session_ends_at'], 'perf_asess_subj_act_end_idx'],
            ['attendance_sessions', ['subject_code', 'created_at'], 'perf_asess_subj_created_idx'],

            // device_bindings
            ['device_bindings', ['device_hash'], 'perf_devbind_hash_idx'],

            // otps
            ['otps', ['user_id', 'purpose', 'used', 'expires_at'], 'perf_otps_user_purp_used_idx'],
            ['otps', ['email', 'purpose', 'used', 'expires_at'], 'perf_otps_email_purp_used_idx'],

            // recovery_codes
            ['recovery_codes', ['user_id', 'used'], 'perf_recov_user_used_idx'],

            // announcements
            ['announcements', ['target_audience', 'target_id'], 'perf_ann_aud_target_idx'],
            ['announcements', ['scheduled_for', 'created_at'], 'perf_ann_sched_created_idx'],

            // activity_log
            ['activity_log', ['created_at'], 'perf_actlog_created_idx'],
            ['activity_log', ['causer_id'], 'perf_actlog_causer_idx'],

            // student_notes
            ['student_notes', ['student_id', 'teacher_id', 'created_at'], 'perf_snotes_stu_tchr_cr_idx'],

            // academic_years
            ['academic_years', ['is_current'], 'perf_acad_years_current_idx'],
        ];
    }

    private function isDuplicateIndexException(QueryException $exception): bool
    {
        $sqlState = (string) ($exception->errorInfo[0] ?? $exception->getCode());
        $driverCode = isset($exception->errorInfo[1]) ? (int) $exception->errorInfo[1] : null;
        $message = strtolower($exception->getMessage());

        // MySQL/TiDB ER_DUP_KEYNAME (1061) and PostgreSQL duplicate_table/index (42P07)
        if ($driverCode === 1061 || $sqlState === '42P07') {
            return true;
        }

        return str_contains($message, 'duplicate key name')
            || (str_contains($message, 'already exists') && (str_contains($message, 'index') || str_contains($message, 'relation')));
    }
};
