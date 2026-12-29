<?php

namespace App\Events;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Contracts\Broadcasting\ShouldRescue;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class TeacherAttendanceUpdated implements ShouldBroadcastNow, ShouldRescue
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public int $teacherId,
        public string $studentName,
        public string $subjectCode,
        public string $status,
        public string $type = 'clock_in',
        public ?string $studentId = null,
        public ?int $attendanceId = null,
        public ?array $stats = null,
        public ?int $sessionId = null
    ) {}

    /**
     * Broadcast on the teacher's private dashboard channel and active student-assistant session channel.
     */
    public function broadcastOn(): array
    {
        $channels = [new PrivateChannel('teacher-dashboard.' . $this->teacherId)];
        if ($this->sessionId !== null && $this->sessionId > 0) {
            $channels[] = new PrivateChannel('assistant-session.' . $this->sessionId);
        }

        return $channels;
    }

    public function broadcastAs(): string
    {
        return 'attendance.updated';
    }

    public function broadcastWith(): array
    {
        return [
            'session_id'      => $this->sessionId,
            'student_name'    => $this->studentName,
            'subject_code'    => $this->subjectCode,
            'status'          => $this->status,
            'type'            => $this->type,
            'student_id'      => $this->studentId,
            'attendance_id'   => $this->attendanceId,
            'time'            => now()->format('H:i:s'),
            'stats'           => $this->stats,
            'total_present'   => $this->stats['total_present'] ?? null,
            'total_late'      => $this->stats['total_late'] ?? null,
            'total_absent'    => $this->stats['total_absent'] ?? null,
            'total_students'  => $this->stats['total_students'] ?? null,
        ];
    }
}
