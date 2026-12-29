<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Every check-in has to update every index of this table, so only useful ones may stay.
 *
 * Added: one index that answers the school-wide counts by day and class without opening the records.
 * Removed: indexes that another index already covers from its first column, and three on columns
 * with only a few different values that no search uses alone.
 */
return new class extends Migration
{
    private const TABLE = 'attendances';

    private const ADDED = ['perf_att_date_subj_cover_idx' => ['date', 'subject_code', 'user_id', 'status', 'excused', 'deleted_at']];

    private const REMOVED = [
        'attendances_date_index' => ['date'],
        'attendances_subject_code_date_index' => ['subject_code', 'date'],
        'attendances_session_id_index' => ['session_id'],
        'attendances_status_index' => ['status'],
        'attendances_monitoring_status_index' => ['monitoring_status'],
        'attendances_verification_channel_index' => ['verification_channel'],
    ];

    public function up(): void
    {
        $this->add(self::ADDED);
        $this->remove(self::REMOVED);
    }

    public function down(): void
    {
        $this->add(self::REMOVED);
        $this->remove(self::ADDED);
    }

    /** @param array<string, list<string>> $indexes */
    private function add(array $indexes): void
    {
        foreach (array_diff_key($indexes, array_flip($this->existing())) as $name => $columns) {
            Schema::table(self::TABLE, fn (Blueprint $table) => $table->index($columns, $name));
        }
    }

    /** @param array<string, list<string>> $indexes */
    private function remove(array $indexes): void
    {
        foreach (array_intersect(array_keys($indexes), $this->existing()) as $name) {
            Schema::table(self::TABLE, fn (Blueprint $table) => $table->dropIndex($name));
        }
    }

    /** @return list<string> */
    private function existing(): array
    {
        return array_column(Schema::getIndexes(self::TABLE), 'name');
    }
};
