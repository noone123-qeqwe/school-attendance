<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Illuminate\Support\HtmlString;

/** Whether attendance can be taken for one class at one moment, and why not. */
final readonly class AttendancePeriod
{
    public const OPEN = 'open';
    public const NOT_YET = 'not_yet';
    public const ENDED = 'ended';
    public const NOT_TODAY = 'not_today';
    public const NO_SCHEDULE = 'no_schedule';
    public const NO_CLASSES = 'no_classes';
    public const NOT_IN_TERM = 'not_in_term';

    public function __construct(
        public string $code,
        public string $status,
        public string $message,
        public CarbonImmutable $checkedAt,
        public ?CarbonImmutable $start = null,
        public ?CarbonImmutable $end = null,
        public ?CarbonImmutable $nextStart = null,
        public ?CarbonImmutable $nextEnd = null,
    ) {}

    public function isOpen(): bool
    {
        return $this->status === self::OPEN;
    }

    /** "Today, 1:00 PM to 3:00 PM", or null when no later class was found. */
    public function nextLabel(): ?string
    {
        if (!$this->nextStart || !$this->nextEnd) {
            return null;
        }

        $day = match (true) {
            $this->nextStart->isSameDay($this->checkedAt) => 'Today',
            $this->nextStart->isSameDay($this->checkedAt->addDay()) => 'Tomorrow',
            default => $this->nextStart->format('l, M j'),
        };

        return $day . ', ' . $this->nextStart->format('g:i A') . ' to ' . $this->nextEnd->format('g:i A');
    }

    /** The reason with the next class. The next class is left out when the reason already names it. */
    public function fullMessage(): string
    {
        $next = in_array($this->status, [self::OPEN, self::NOT_YET], true) ? null : $this->nextLabel();

        return $next === null ? $this->message : "{$this->message} Next: {$next}.";
    }

    /** Seconds until this answer can change by itself. */
    public function changesIn(): ?int
    {
        $at = $this->isOpen() ? $this->end : $this->nextStart;

        return $at === null ? null : max(1, $at->getTimestamp() - $this->checkedAt->getTimestamp());
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'code' => $this->code,
            'open' => $this->isOpen(),
            'status' => $this->status,
            'message' => $this->fullMessage(),
            'next' => $this->nextLabel(),
            'ends_at' => $this->isOpen() ? $this->end?->getTimestamp() : null,
            'changes_in' => $this->changesIn(),
        ];
    }

    /** Attributes for a link that takes attendance. It has no address while attendance is closed. */
    public static function gate(string $code, string $href, bool $enabled, string $reason): HtmlString
    {
        $html = 'data-aw="' . e($code) . '" data-aw-href="' . e($href) . '"';

        return new HtmlString($html . ($enabled
            ? ' href="' . e($href) . '"'
            : ' role="link" tabindex="0" aria-disabled="true" title="' . e($reason) . '"'));
    }
}
