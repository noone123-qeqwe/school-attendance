<?php

namespace App\Listeners;

use App\Events\AttendanceQrChanged;
use App\Jobs\SendTeacherQrNotification;

class QueueTeacherQrNotification
{
    public function handle(AttendanceQrChanged $event): void
    {
        // The code changes by itself every few seconds; that is not news for the teacher.
        if ($event->changeType === 'rotated') {
            return;
        }

        SendTeacherQrNotification::dispatch(
            $event->teacherId,
            $event->generatorId,
            $event->subjectCode,
            $event->tokenId,
            $event->changeType,
            $event->generatorName,
        );
    }
}
