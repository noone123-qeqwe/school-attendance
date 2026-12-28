<?php

namespace App\Jobs;

use App\Services\PhoneNotifications\PhoneNotificationService;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Sends alerts to phones seconds after they are saved. The scheduled command catches what this misses. */
class SendNewPhoneAlerts implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $tries = 1;
    public int $timeout = 80;
    // A lock left by a cancelled save must not hold up the next alerts for long.
    public int $uniqueFor = 30;

    public function __construct()
    {
        $this->afterCommit();
        // Alerts saved one by one for the same person can then arrive together.
        $this->delay(2);
    }

    public function handle(PhoneNotificationService $phones): void
    {
        $phones->sendPending();
    }
}
