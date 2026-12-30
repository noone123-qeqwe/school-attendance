<?php

namespace App\Support;

use Illuminate\Http\Request;
use Spatie\Activitylog\Models\Activity;

/**
 * Keeps one audit log entry per change. Saving a record writes an automatic entry ("updated"), and the
 * code that made the change often adds one in plain words. The worded entry then takes over the values
 * before and after, and the automatic one goes. Only entries of the same request and record are joined.
 */
final class OneAuditEntry
{
    private ?Request $request = null;

    /** @var array<string, list<Activity>> automatic entries of this request, by record */
    private array $automatic = [];

    /** @var list<int|string> entries whose values were taken over */
    private array $joined = [];

    public static function register(): void
    {
        app()->scoped(self::class);
        Activity::creating(static fn (Activity $entry) => app(self::class)->takeOver($entry));
        Activity::created(static fn (Activity $entry) => app(self::class)->written($entry));
    }

    private function takeOver(Activity $entry): void
    {
        if ($this->request !== request()) {
            $this->request = request();
            $this->automatic = [];
        }
        $this->joined = [];
        if (self::isAutomatic($entry)) {
            return;
        }

        $values = ['attributes' => [], 'old' => []];
        foreach ($this->automatic[self::record($entry)] ?? [] as $automatic) {
            $values['attributes'] = ($automatic->properties['attributes'] ?? []) + $values['attributes'];
            $values['old'] += $automatic->properties['old'] ?? [];
            $entry->event = $automatic->event;
            $this->joined[] = $automatic->getKey();
        }
        if ($this->joined !== []) {
            $entry->properties = collect(array_filter($values))->merge($entry->properties ?? []);
        }
    }

    private function written(Activity $entry): void
    {
        if (self::isAutomatic($entry)) {
            $this->automatic[self::record($entry)][] = $entry;
        } elseif ($this->joined !== []) {
            unset($this->automatic[self::record($entry)]);
            Activity::whereKey($this->joined)->delete();
            $this->joined = [];
        }
    }

    private static function isAutomatic(Activity $entry): bool
    {
        return $entry->event !== null && $entry->description === $entry->event;
    }

    private static function record(Activity $entry): string
    {
        return $entry->subject_type . '#' . $entry->subject_id;
    }
}
