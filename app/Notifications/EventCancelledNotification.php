<?php

namespace App\Notifications;

use App\Models\Event;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class EventCancelledNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public $event;

    /**
     * Create a new notification instance.
     */
    public function __construct(Event $event)
    {
        $this->event = $event;
    }

    /**
     * Get the notification's delivery channels.
     *
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $payload = $this->toArray($notifiable);

        return (new MailMessage)
            ->subject($payload['title'])
            ->line($payload['message'])
            ->action('View Calendar', $payload['link']);
    }

    /**
     * Get the array representation of the notification.
     *
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        $type = str_replace('_', ' ', (string) $this->event->type);
        $dateLabel = $this->event->date ? $this->event->date->format('M j') : 'TBD';
        return [
            'title' => "Event Cancelled: {$this->event->name}",
            'message' => "The {$type} scheduled for {$dateLabel} has been cancelled.",
            'icon' => 'bi-calendar-x',
            'link' => route('student.calendar')
        ];
    }
}
