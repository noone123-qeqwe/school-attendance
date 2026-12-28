<?php

namespace App\Console\Commands;

use App\Services\PhoneNotifications\PhoneNotificationService;
use Illuminate\Console\Command;

class SendPhoneNotifications extends Command
{
    protected $signature = 'notifications:send-to-phones';
    protected $description = 'Send new alerts to phones with the Android app';

    public function handle(PhoneNotificationService $phones): int
    {
        $this->info($phones->sendPending().' people notified.');

        return self::SUCCESS;
    }
}
