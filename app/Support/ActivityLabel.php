<?php

namespace App\Support;

use Illuminate\Support\Str;
use Spatie\Activitylog\Models\Activity;

/** Turns stored log entries such as "created" or "session_extended" into plain words. */
class ActivityLabel
{
    public static function for(Activity $log): string
    {
        $text = trim((string) $log->description);
        if ($text === '') {
            return 'Activity recorded';
        }

        if (in_array($text, ['created', 'updated', 'deleted', 'restored'], true) && $log->subject_type) {
            return ucfirst($text).' '.self::subject($log);
        }

        return preg_match('/^[a-z0-9_]+$/', $text) ? Str::ucfirst(str_replace('_', ' ', $text)) : Str::ucfirst($text);
    }

    public static function subject(Activity $log): string
    {
        return str_replace('mis ', 'MIS ', Str::lower(Str::headline(class_basename((string) $log->subject_type))));
    }
}
