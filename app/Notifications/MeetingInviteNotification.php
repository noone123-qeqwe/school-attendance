<?php

namespace App\Notifications;

use App\Models\Event;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class MeetingInviteNotification extends Notification implements ShouldQueue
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
        $dateLabel = $this->event->date ? $this->event->date->format('M j, Y') : 'TBD';
        $timeLabel = $this->event->start_time ? ' at ' . $this->event->start_time->format('h:i A') : '';
        $organizerName = $this->event->organizer?->name ?? 'an organizer';
        return [
            'title' => "New Meeting Invitation: {$this->event->name}",
            'message' => "You have been invited to a meeting on {$dateLabel}{$timeLabel} by {$organizerName}.",
            'icon' => 'bi-envelope-paper-heart',
            'link' => route('student.calendar')
        ];
    }
}
