<?php

namespace App\Enums;

enum MisImportStatus: string
{
    case Received = 'received';
    case Processing = 'processing';
    case NeedsMapping = 'needs_mapping';
    case NeedsReview = 'needs_review';
    case Failed = 'failed';
    case Rejected = 'rejected';
    case Applied = 'applied';
    case RolledBack = 'rolled_back';

    public function label(): string
    {
        return match ($this) {
            self::Received => 'Waiting to be read',
            self::Processing => 'Being read',
            self::NeedsMapping => 'Unknown layout',
            self::NeedsReview => 'Ready to review',
            self::Failed => 'Could not be read',
            self::Rejected => 'Discarded',
            self::Applied => 'Applied',
            self::RolledBack => 'Undone',
        };
    }

    /** One of the existing badge colours. */
    public function badge(): string
    {
        return match ($this) {
            self::Received, self::Processing => 'info',
            self::NeedsMapping, self::NeedsReview => 'warning',
            self::Applied => 'success',
            self::Failed => 'danger',
            self::Rejected, self::RolledBack => 'default',
        };
    }

    public function isBusy(): bool
    {
        return $this === self::Received || $this === self::Processing;
    }

    public function canBecome(self $next): bool
    {
        return in_array($next, match ($this) {
            // A job that was cut off starts again, so Processing can repeat.
            self::Received, self::Processing => [self::Processing, self::NeedsMapping, self::NeedsReview, self::Failed],
            self::NeedsMapping => [self::NeedsReview, self::Rejected],
            self::NeedsReview => [self::NeedsReview, self::Rejected, self::Applied],
            self::Applied => [self::RolledBack],
            self::Failed => [self::Received, self::Rejected],
            self::Rejected, self::RolledBack => [],
        }, true);
    }
}
