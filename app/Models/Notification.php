<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Notification extends Model
{
    protected $fillable = [
        'user_id',
        'related_user_id',
        'announcement_id',
        'sent_by',
        'type',
        'subject_code',
        'message',
        'is_read',
        'archived_at',
    ];

    protected $casts = [
        'user_id' => 'integer',
        'related_user_id' => 'integer',
        'announcement_id' => 'integer',
        'sent_by' => 'integer',
        'archived_at' => 'datetime',
        'is_read' => 'boolean',
    ];

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<User, $this> */
    public function relatedStudent(): BelongsTo
    {
        return $this->belongsTo(User::class, 'related_user_id');
    }

    /** @return HasMany<ParentNotificationRead, $this> */
    public function parentReads(): HasMany
    {
        return $this->hasMany(ParentNotificationRead::class);
    }

    /** @return BelongsTo<User, $this> */
    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sent_by');
    }

    /** @return BelongsTo<Announcement, $this> */
    public function announcement(): BelongsTo
    {
        return $this->belongsTo(Announcement::class);
    }

    /** @return BelongsTo<Subject, $this> */
    public function subject(): BelongsTo
    {
        return $this->belongsTo(Subject::class, 'subject_code', 'code');
    }

    // Scopes
    public function scopeActive($query)
    {
        return $query->whereNull('archived_at');
    }

    public function scopeArchived($query)
    {
        return $query->whereNotNull('archived_at');
    }

    // Helper methods
    public function isArchived()
    {
        return !is_null($this->archived_at);
    }

    public function archive()
    {
        $this->update(['archived_at' => now()]);
    }

    public function unarchive()
    {
        $this->update(['archived_at' => null]);
    }
}
