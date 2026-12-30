<?php

namespace App\Support;

use App\Models\Attendance;
use App\Models\AttendanceCorrection;
use App\Models\AttendanceSession;
use App\Models\ExcuseSubmission;
use App\Models\User;
use App\Models\Warning;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Spatie\Activitylog\Models\Activity;

/** Turns stored log entries such as "created" or "session_extended" into plain words with names. */
class ActivityLabel
{
    /** Records that belong to one person. */
    private const ABOUT_A_PERSON = [Attendance::class, AttendanceCorrection::class, ExcuseSubmission::class, Warning::class];

    /** Fields that hold a person's number, with the word shown for them. */
    private const PEOPLE = ['user_id' => 'person', 'reviewed_by' => 'reviewed_by', 'sent_by' => 'sent_by', 'created_by' => 'created_by'];

    /** @var array<int, string> */
    private array $names = [];

    /** @param Collection<int, Activity> $logs one page of the log, so the names take a few queries and not one per row */
    public function __construct(Collection $logs)
    {
        // Deleted records keep their name in the log.
        $kinds = [User::class, AttendanceSession::class, ...self::ABOUT_A_PERSON];
        foreach ($logs->whereIn('subject_type', $kinds)->groupBy('subject_type') as $type => $entries) {
            $query = in_array($type, [User::class, Attendance::class], true) ? $type::withTrashed() : $type::query();
            $records = $query->findMany($entries->pluck('subject_id')->unique())->keyBy('id');
            $entries->each(fn (Activity $log) => $log->setRelation('subject', $records->get($log->subject_id)));
        }

        $ids = [];
        foreach ($logs as $log) {
            $ids[] = self::personId($log);
            foreach (['attributes', 'old'] as $side) {
                foreach (array_keys(self::PEOPLE) as $key) {
                    $ids[] = $log->properties[$side][$key] ?? null;
                }
            }
        }
        $ids = array_unique(array_filter($ids, 'is_numeric'));
        if ($ids !== []) {
            $this->names = User::withTrashed()->whereIn('id', $ids)->pluck('name', 'id')->all();
        }
    }

    public function for(Activity $log): string
    {
        $text = trim((string) $log->description);
        if ($text === '') {
            return 'Activity recorded';
        }
        if (in_array($text, ['created', 'updated', 'deleted', 'restored'], true) && $log->subject_type) {
            return $this->recordChange($log, $text);
        }

        $session = ['attendance_session_started' => 'Opened attendance', 'attendance_session_closed' => 'Closed attendance', 'session_extended' => 'Gave more time'][$text] ?? null;
        if ($session !== null && $log->subject instanceof AttendanceSession) {
            return "{$session} for {$log->subject->subject_code}";
        }

        if (preg_match('/^[a-z0-9_]+$/', $text)) {
            $text = str_replace(['_', 'qr '], [' ', 'QR '], $text);
            $code = $log->properties['subject_code'] ?? null;

            return Str::ucfirst($text).(is_string($code) && $code !== '' ? ', '.$code : '');
        }

        $name = $this->person($log);
        $text = preg_replace([
            '/^Teacher override: (.+) marked as (\w+) for (.+)$/',
            '/^Admin override: Attendance ID #\d+ for (.+) changed from/',
            '/^(Deleted class schedule) #\d+/',
        ], ['Marked $1 $2, $3', 'Changed $1 from', '$1'], $text);
        if ($name !== null) {
            $text = preg_replace(
                ['/^Attendance status overridden from/', '/^Attendance corrected to/'],
                ['Changed '.addcslashes($name, '\\$').' from', 'Corrected '.addcslashes($name, '\\$').' to'],
                $text
            );
        }

        // "Marked Ana absent", as in the rest of the log.
        $text = preg_replace_callback('/^(?:Marked .+? (?=\w+, )|Changed .+? from |Corrected .+? to )\w+(?: to \w+)?/', static function (array $found): string {
            return preg_replace_callback('/\b(?:Present|Late|Absent|Excused)\b(?=$| to )/', static fn (array $status): string => Str::lower($status[0]), $found[0]);
        }, $text);

        return Str::ucfirst($text);
    }

    /** What the entry is about, by name. Null when the label already says it or nothing is known. */
    public function about(Activity $log): ?string
    {
        $record = $log->subject;
        if ($log->subject_type === User::class) {
            return $record?->name;
        }
        if ($record instanceof Attendance) {
            return implode(' · ', array_filter([$this->person($log), $record->subject_code, self::classDay($log)]));
        }

        return $log->subject_type ? implode(' · ', array_filter([ucfirst(self::subject($log)), $this->person($log), $record?->subject_code])) : null;
    }

    /** The day of the class an attendance entry is for, which can differ from the day of the entry. */
    public static function classDay(Activity $log): ?string
    {
        return $log->subject instanceof Attendance && $log->subject->date ? Carbon::parse($log->subject->date)->format('M j, Y') : null;
    }

    public static function subject(Activity $log): string
    {
        return str_replace('mis ', 'MIS ', Str::lower(Str::headline(class_basename((string) $log->subject_type))));
    }

    /**
     * The changed fields for reading: names for people, plain dates and yes or no, without internal numbers.
     *
     * @param  array<string, mixed>  $properties
     * @return array<string, mixed>
     */
    public function readable(array $properties): array
    {
        $shown = [];
        foreach ($properties as $key => $value) {
            if (in_array($key, ['attributes', 'old'], true) && is_array($value)) {
                $shown[$key] = $this->readable($value);
            } elseif (isset(self::PEOPLE[$key])) {
                $shown[self::PEOPLE[$key]] = $value === null ? null : ($this->names[(int) $value] ?? 'Account no longer exists');
            } elseif ($key === 'subject_code') {
                $shown['class'] = $value;
            } elseif ($value === '[REDACTED]' || preg_match('/_ids?$/', (string) $key)) {
                continue;
            } elseif (is_bool($value)) {
                $shown[$key] = $value ? 'Yes' : 'No';
            } elseif (preg_match('/_at$/', (string) $key) && (is_int($value) || is_string($value)) && $value !== '') {
                $shown[$key] = rescue(fn () => (is_numeric($value) ? Carbon::createFromTimestamp((int) $value) : Carbon::parse($value))->timezone('Asia/Manila')->format('M j, Y g:i A'), $value, false);
            } else {
                $shown[$key] = $value;
            }
        }

        return $shown;
    }

    private function recordChange(Activity $log, string $did): string
    {
        $new = $log->properties['attributes'] ?? [];
        $old = $log->properties['old'] ?? [];
        $name = $this->person($log);
        $code = $new['subject_code'] ?? $log->subject?->subject_code ?? $old['subject_code'] ?? null;
        $in = $code ? ', '.$code : '';

        $label = match ($log->subject_type) {
            Attendance::class => match (true) {
                $name === null => null,
                $did === 'created' && isset($new['status']) => "Marked {$name} ".Str::lower($new['status']).$in,
                $did === 'updated' && isset($new['status'], $old['status']) => "Changed {$name} from ".Str::lower($old['status']).' to '.Str::lower($new['status']).$in,
                default => ucfirst($did)." attendance of {$name}{$in}",
            },
            AttendanceSession::class => match (true) {
                ! $code => null,
                $did === 'created' => "Opened attendance for {$code}",
                $did === 'updated' && ($new['active'] ?? null) === false => "Closed attendance for {$code}",
                default => ucfirst($did)." attendance session for {$code}",
            },
            User::class => $name === null ? null : ucfirst($did)." account of {$name}",
            ExcuseSubmission::class => $name === null ? null : ($did === 'updated' && in_array($new['status'] ?? null, ['approved', 'rejected'], true)
                ? ($new['status'] === 'approved' ? 'Approved' : 'Declined')." excuse of {$name}"
                : ($did === 'created' ? 'Sent' : ucfirst($did))." excuse of {$name}"),
            AttendanceCorrection::class => $name === null ? null : ucfirst($did)." correction request of {$name}",
            Warning::class => $name === null ? null : ($did === 'created' ? "Sent a warning to {$name}" : ucfirst($did)." warning of {$name}").$in,
            default => null,
        };

        return $label ?? ucfirst($did).' '.self::subject($log);
    }

    private function person(Activity $log): ?string
    {
        $id = self::personId($log);

        return $log->subject_type === User::class
            ? ($log->subject?->name ?? $log->properties['attributes']['name'] ?? $log->properties['old']['name'] ?? null)
            : ($id === null ? null : ($this->names[(int) $id] ?? null));
    }

    private static function personId(Activity $log): mixed
    {
        return in_array($log->subject_type, self::ABOUT_A_PERSON, true)
            ? ($log->subject?->user_id ?? $log->subject?->student_id ?? $log->properties['attributes']['user_id'] ?? $log->properties['old']['user_id'] ?? null)
            : null;
    }
}
