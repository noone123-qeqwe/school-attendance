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
 */
class MisImportBatch extends Model
{
    protected $fillable = ['document_id', 'mapping_profile_id', 'status', 'category', 'student_count', 'issue_count', 'labels', 'issues', 'error'];

    protected $casts = [
        'status' => MisImportStatus::class,
        'student_count' => 'integer',
        'issue_count' => 'integer',
        'labels' => 'array',
        'issues' => 'array',
    ];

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
}
