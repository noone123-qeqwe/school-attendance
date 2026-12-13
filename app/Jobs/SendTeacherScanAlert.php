<?php

namespace App\Jobs;

use App\Models\Notification;
use App\Models\User;
use App\View\Composers\SidebarComposer;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class SendTeacherScanAlert implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public int $teacherId,
        public int $sessionId,
        public string $subjectCode,
        public string $reason,
        public ?int $studentId,
    ) {}

    public function handle(): void
    {
        if (!User::whereKey($this->teacherId)->exists()) {
            return;
        }

        $sentBy = ($this->studentId && User::whereKey($this->studentId)->exists())
            ? $this->studentId
            : $this->teacherId;

        Notification::firstOrCreate([
            'user_id' => $this->teacherId,
            'type' => 'attendance_scan_alert',
            'subject_code' => $this->subjectCode,
            'message' => "Suspicious scan in session #{$this->sessionId}: {$this->reason}"
                . ($this->studentId ? " (student #{$this->studentId})." : '.'),
        ], ['sent_by' => $sentBy, 'is_read' => false]);

        SidebarComposer::forgetTeacherCache($this->teacherId);
    }
}
