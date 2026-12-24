<?php

namespace App\Models;

use App\Enums\MisImportStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One reading of an MIS file and its progress.
 *
 * @property MisImportStatus $status
 * @property list<string>|null $labels
 * @property list<array{type: string, severity: string, field: string, message: string, cell: string|null}>|null $issues
 * @property \Illuminate\Support\Carbon|null $applied_at
 * @property \Illuminate\Support\Carbon|null $undone_at
 * @property list<string>|null $undo_notes
 */
class MisImportBatch extends Model
{
    protected $fillable = ['document_id', 'mapping_profile_id', 'status', 'category', 'student_count', 'issue_count', 'labels', 'issues', 'error',
        'applied_by', 'applied_at', 'undone_by', 'undone_at', 'undo_notes'];

    protected $casts = [
        'status' => MisImportStatus::class,
        'student_count' => 'integer',
        'issue_count' => 'integer',
        'labels' => 'array',
        'issues' => 'array',
        'applied_at' => 'datetime',
        'undone_at' => 'datetime',
        'undo_notes' => 'array',
    ];

    /** Nothing reads the file: no queue worker is running, or the reading was cut off. */
    public function isStuck(): bool
    {
        // The job itself stops after 80 seconds.
        $limit = $this->status === MisImportStatus::Processing ? 100 : 20;

        return $this->status->isBusy() && $this->updated_at?->lt(now()->subSeconds($limit)) === true;
    }

    /** An applied or undone import stays, because it records what changed in the classes. */
    public function canBeDeleted(): bool
    {
        return $this->applied_at === null
            && ($this->status !== MisImportStatus::Processing || $this->isStuck())
            && !in_array($this->status, [MisImportStatus::Applied, MisImportStatus::RolledBack], true);
    }

    /** @return BelongsTo<MisDocument, $this> */
    public function document(): BelongsTo
    {
        return $this->belongsTo(MisDocument::class, 'document_id');
    }

    /** @return BelongsTo<MisMappingProfile, $this> */
    public function mappingProfile(): BelongsTo
    {
        return $this->belongsTo(MisMappingProfile::class, 'mapping_profile_id');
    }

    /** @return HasMany<MisImportRow, $this> */
    public function rows(): HasMany
    {
        return $this->hasMany(MisImportRow::class, 'batch_id');
    }

    /** @return HasMany<MisImportRow, $this> The class of each sheet, without the students */
    public function classRows(): HasMany
    {
        return $this->rows()->where('kind', MisImportRow::KIND_CLASS)->orderBy('group_no');
    }

    /** @return HasMany<MisImportChange, $this> */
    public function changes(): HasMany
    {
        return $this->hasMany(MisImportChange::class, 'batch_id');
    }

    /** @return BelongsTo<User, $this> */
    public function applier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'applied_by');
    }

    /** @return BelongsTo<User, $this> */
    public function undoer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'undone_by');
    }
}
