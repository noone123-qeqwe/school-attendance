<?php

namespace App\Events;

use App\Events\Concerns\NeedsLiveConnection;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Broadcasting\ShouldRescue;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class NotificationSent implements ShouldBroadcast, ShouldRescue
{
    use Dispatchable, InteractsWithSockets, NeedsLiveConnection, SerializesModels;

    public function __construct(
        public int    $userId,
        public string $message,
        public string $type
    ) {}

    /**
     * Broadcast on a private channel per student.
     */
    public function broadcastOn(): array
    {
        return [new PrivateChannel('notifications.' . $this->userId)];
    }

    public function broadcastAs(): string
    {
        return 'notification.sent';
    }

    public function broadcastWith(): array
    {
        return [
            'message' => $this->message,
            'type'    => $this->type,
        ];
    }
}
