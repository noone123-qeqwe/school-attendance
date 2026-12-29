<?php

namespace App\Support;

/** How much a notification matters, worked out from its type. Used by every role's list and bell menu. */
enum NotificationLevel: string
{
    case Urgent = 'urgent';
    case Important = 'important';
    case Info = 'info';

    private const URGENT = [
        'warning_3', 'warning_consecutive_3', 'system_absence_threshold', 'chronic_absenteeism', 'security', 'security_alert',
        'geofence_left', 'geofence_unconfirmed', 'geofence_escaped',
    ];

    private const IMPORTANT = [
        'absence', 'absence_alert', 'absent_alert', 'early_warning_flag',
        'excuse', 'excuse_submitted', 'excuse_rejected', 'faculty_excuse',
        'correction_submitted', 'correction_rejected',
        'meeting', 'calendar_reschedule', 'attendance_scan_alert',
    ];

    public static function for(?string $type): self
    {
        $type = strtolower(trim((string) $type));

        return match (true) {
            in_array($type, self::URGENT, true) => self::Urgent,
            in_array($type, self::IMPORTANT, true), str_contains($type, 'warning') => self::Important,
            default => self::Info,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Urgent => 'Urgent',
            self::Important => 'Important',
            self::Info => 'For your info',
        };
    }
}
