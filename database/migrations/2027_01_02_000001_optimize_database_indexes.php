<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add missing foreign-key, sort, and covering indexes across high-traffic
     * tables, then drop exact/strict-left-prefix redundant indexes to reduce
     * write amplification on high-churn tables.
     */
    public function up(): void
    {
        $existingTables = array_flip(array_map('strtolower', Schema::getTableListing(schemaQualified: false)));

        $groupedAdds = [];
        foreach ($this->addedIndexes() as [$table, $columns, $indexName]) {
            $groupedAdds[$table][] = [$columns, $indexName];
        }

        foreach ($groupedAdds as $table => $specs) {
            if (!isset($existingTables[strtolower($table)]) && !Schema::hasTable($table)) {
                continue;
            }

            $existingColumns = array_flip(array_map('strtolower', Schema::getColumnListing($table)));
            [$existingIndexNames, $existingColumnSets] = $this->inspectIndexes($table);

            $pending = [];
            foreach ($specs as [$columns, $indexName]) {
                if (!$this->allColumnsExist($columns, $existingColumns)) {
                    continue;
                }

                $colKey = implode(',', array_map('strtolower', $columns));
                if (isset($existingIndexNames[strtolower($indexName)]) || isset($existingColumnSets[$colKey])) {
                    continue;
                }

                $pending[] = [$columns, $indexName];
            }

            if ($pending === []) {
                continue;
            }

            $this->addIndexesToTable($table, $pending);
        }

        $groupedDrops = [];
        foreach ($this->redundantIndexes() as [$table, $indexName, $_columns, $supersededBy]) {
            $groupedDrops[$table][] = [$indexName, $supersededBy];
        }

        foreach ($groupedDrops as $table => $specs) {
            if (!isset($existingTables[strtolower($table)]) && !Schema::hasTable($table)) {
                continue;
            }

            [$existingIndexNames] = $this->inspectIndexes($table);
            $toDrop = [];
            foreach ($specs as [$indexName, $supersededBy]) {
                if (
                    isset($existingIndexNames[strtolower($indexName)])
                    && isset($existingIndexNames[strtolower($supersededBy)])
                ) {
                    $toDrop[] = $indexName;
                }
            }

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

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // 1. Restore previously dropped redundant indexes before dropping their replacements.
        $groupedRestores = [];
        foreach ($this->redundantIndexes() as [$table, $indexName, $columns, $_supersededBy]) {
            $groupedRestores[$table][] = [$columns, $indexName];
        }

        foreach ($groupedRestores as $table => $specs) {
            if (!Schema::hasTable($table)) {
                continue;
            }

            $existingColumns = array_flip(array_map('strtolower', Schema::getColumnListing($table)));
            [$existingIndexNames] = $this->inspectIndexes($table);

            $pending = [];
            foreach ($specs as [$columns, $indexName]) {
                if (!$this->allColumnsExist($columns, $existingColumns)) {
                    continue;
                }
                if (isset($existingIndexNames[strtolower($indexName)])) {
                    continue;
                }
                $pending[] = [$columns, $indexName];
            }

            if ($pending !== []) {
                $this->addIndexesToTable($table, $pending);
            }
        }

        // 2. Drop newly added indexes.
        $groupedDrops = [];
        foreach (array_reverse($this->addedIndexes()) as [$table, $_columns, $indexName]) {
            $groupedDrops[$table][] = $indexName;
        }

        foreach ($groupedDrops as $table => $indexNames) {
            if (!Schema::hasTable($table)) {
                continue;
            }

            [$existingIndexNames] = $this->inspectIndexes($table);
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

    /**
     * @return list<array{0: string, 1: list<string>, 2: string}>
     */
    private function addedIndexes(): array
    {
        return [
            // sections
            ['sections', ['course_id', 'deleted_at'], 'perf_sections_course_del_idx'],
            ['sections', ['deleted_at', 'year_level', 'name'], 'perf_sections_del_year_name_idx'],

            // courses
            ['courses', ['department_id', 'deleted_at'], 'perf_courses_dept_del_idx'],
            ['courses', ['name', 'deleted_at'], 'perf_courses_name_del_idx'],

            // subjects
            ['subjects', ['deleted_at', 'academic_year_id', 'code'], 'perf_subjects_del_term_code_idx'],
            ['subjects', ['deleted_at', 'name'], 'perf_subjects_del_name_idx'],

            // announcements
            ['announcements', ['deleted_at', 'created_at'], 'perf_ann_del_created_idx'],

            // class_schedules
            ['class_schedules', ['deleted_at', 'created_at'], 'perf_csched_del_created_idx'],
            ['class_schedules', ['deleted_at', 'updated_at', 'id'], 'perf_csched_del_updated_idx'],

            // excuse_submissions & attendance_corrections (unfiltered newest pagination)
            ['excuse_submissions', ['created_at'], 'perf_excuse_created_idx'],
            ['attendance_corrections', ['created_at'], 'perf_corr_created_idx'],

            // excuse_comments
            ['excuse_comments', ['excuse_submission_id', 'created_at'], 'perf_exc_comments_sub_cr_idx'],

            // subject_materials
            ['subject_materials', ['subject_id', 'created_at'], 'perf_subj_materials_subj_cr_idx'],

            // phone_notification_devices
            ['phone_notification_devices', ['user_id', 'created_at'], 'perf_phone_notif_user_cr_idx'],

            // face_biometric_sessions
            ['face_biometric_sessions', ['user_id', 'purpose', 'status', 'expires_at'], 'perf_face_sess_user_purp_stat_idx'],

            // profile_face_photos (covering lookup avoiding image_ciphertext pages)
            ['profile_face_photos', ['source_path', 'user_id'], 'perf_pfphotos_source_user_idx'],

            // mis_import_changes & mis_aliases
            ['mis_import_changes', ['batch_id', 'id'], 'perf_mis_changes_batch_idx'],
            ['mis_import_changes', ['user_id'], 'perf_mis_changes_user_idx'],
            ['mis_aliases', ['user_id'], 'perf_mis_aliases_user_idx'],

            // leaves
            ['leaves', ['student_id', 'status'], 'perf_leaves_student_status_idx'],

            // event sub-tables
            ['event_attendances', ['event_id', 'student_id'], 'perf_ev_attd_event_stu_idx'],
            ['event_attendee_groups', ['event_id'], 'perf_ev_grp_event_idx'],
            ['event_reschedule_logs', ['event_id', 'created_at'], 'perf_ev_resched_event_cr_idx'],

            // backup_logs
            ['backup_logs', ['created_at'], 'perf_backup_logs_created_idx'],

            // jobs & personal_access_tokens
            ['jobs', ['queue', 'reserved_at', 'available_at'], 'perf_jobs_queue_res_avail_idx'],
            ['personal_access_tokens', ['expires_at'], 'perf_pat_expires_idx'],
        ];
    }

    /**
     * @return list<array{0: string, 1: string, 2: list<string>, 3: string}>
     */
    private function redundantIndexes(): array
    {
        return [
            ['attendance_corrections', 'idx_attendance_corrections_attendance_status', ['attendance_id', 'status'], 'perf_corr_att_status_idx'],
            ['otps', 'otps_email_purpose_index', ['email', 'purpose'], 'perf_otps_email_purp_used_idx'],
            ['otps', 'otps_email_index', ['email'], 'perf_otps_email_purp_used_idx'],
            ['jobs', 'jobs_queue_index', ['queue'], 'perf_jobs_queue_res_avail_idx'],
        ];
    }

    /**
     * @return array{0: array<string, bool>, 1: array<string, bool>}
     */
    private function inspectIndexes(string $table): array
    {
        $existingIndexNames = [];
        $existingColumnSets = [];

        foreach (Schema::getIndexes($table) as $idx) {
            if (!empty($idx['name'])) {
                $existingIndexNames[strtolower((string) $idx['name'])] = true;
            }
            if (!empty($idx['columns']) && is_array($idx['columns'])) {
                $colKey = implode(',', array_map('strtolower', $idx['columns']));
                $existingColumnSets[$colKey] = true;
            }
        }

        return [$existingIndexNames, $existingColumnSets];
    }

    /**
     * @param list<string> $columns
     * @param array<string, mixed> $existingColumns
     */
    private function allColumnsExist(array $columns, array $existingColumns): bool
    {
        foreach ($columns as $col) {
            if (!isset($existingColumns[strtolower($col)])) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param list<array{0: list<string>, 1: string}> $pending
     */
    private function addIndexesToTable(string $table, array $pending): void
    {
        try {
            Schema::table($table, static function (Blueprint $blueprint) use ($pending): void {
                foreach ($pending as [$columns, $indexName]) {
                    $blueprint->index($columns, $indexName);
                }
            });
        } catch (QueryException $exception) {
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

    private function isDuplicateIndexException(QueryException $exception): bool
    {
        $sqlState = (string) ($exception->errorInfo[0] ?? $exception->getCode());
        $driverCode = isset($exception->errorInfo[1]) ? (int) $exception->errorInfo[1] : null;
        $message = strtolower($exception->getMessage());

        if ($driverCode === 1061 || $sqlState === '42P07') {
            return true;
        }

        return str_contains($message, 'duplicate key name')
            || (str_contains($message, 'already exists') && (str_contains($message, 'index') || str_contains($message, 'relation')));
    }
};
