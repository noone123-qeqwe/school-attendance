<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('device_bindings') && !Schema::hasColumn('device_bindings', 'locked_by_role')) {
            Schema::table('device_bindings', function (Blueprint $table) {
                $table->string('locked_by_role', 30)->nullable()->after('locked_reason');
            });
        }

        if (Schema::hasTable('excuse_submissions')) {
            // Keep the earliest submission per attendance_id before adding the unique constraint.
            $duplicateAttendanceIds = DB::table('excuse_submissions')
                ->select('attendance_id')
                ->whereNotNull('attendance_id')
                ->groupBy('attendance_id')
                ->havingRaw('COUNT(*) > 1')
                ->pluck('attendance_id');

            foreach ($duplicateAttendanceIds as $attendanceId) {
                $keepId = DB::table('excuse_submissions')
                    ->where('attendance_id', $attendanceId)
                    ->orderBy('id')
                    ->value('id');

                DB::table('excuse_submissions')
                    ->where('attendance_id', $attendanceId)
                    ->where('id', '!=', $keepId)
                    ->delete();
            }

            if (!$this->indexExists('excuse_submissions', 'excuse_submissions_attendance_id_unique')) {
                Schema::table('excuse_submissions', function (Blueprint $table) {
                    $table->unique('attendance_id', 'excuse_submissions_attendance_id_unique');
                });
            }
        }

        if (Schema::hasTable('attendance_corrections')
            && !$this->indexExists('attendance_corrections', 'idx_attendance_corrections_attendance_status')) {
            Schema::table('attendance_corrections', function (Blueprint $table) {
                $table->index(['attendance_id', 'status'], 'idx_attendance_corrections_attendance_status');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('attendance_corrections')
            && $this->indexExists('attendance_corrections', 'idx_attendance_corrections_attendance_status')) {
            Schema::table('attendance_corrections', function (Blueprint $table) {
                $table->dropIndex('idx_attendance_corrections_attendance_status');
            });
        }

        if (Schema::hasTable('excuse_submissions')
            && $this->indexExists('excuse_submissions', 'excuse_submissions_attendance_id_unique')) {
            Schema::table('excuse_submissions', function (Blueprint $table) {
                $table->dropUnique('excuse_submissions_attendance_id_unique');
            });
        }

        if (Schema::hasTable('device_bindings') && Schema::hasColumn('device_bindings', 'locked_by_role')) {
            Schema::table('device_bindings', function (Blueprint $table) {
                $table->dropColumn('locked_by_role');
            });
        }
    }

    private function indexExists(string $table, string $indexName): bool
    {
        $driver = DB::getDriverName();
        if ($driver === 'sqlite') {
            $rows = DB::select("PRAGMA index_list('{$table}')");
            foreach ($rows as $row) {
                if (($row->name ?? '') === $indexName) {
                    return true;
                }
            }
            return false;
        }

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            $rows = DB::select('SHOW INDEX FROM `' . $table . '` WHERE Key_name = ?', [$indexName]);
            return !empty($rows);
        }

        return false;
    }
};
