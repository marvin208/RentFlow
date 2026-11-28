<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

class RentFlowNotification extends Notification
{
    use Queueable;

    public function __construct(private readonly string $event, private readonly string $title, private readonly string $message, private readonly ?string $url = null, private readonly ?string $reminderKey = null, private readonly bool $simulated = false, private readonly array $context = []) {}

    public function via(object $notifiable): array { return ['database']; }

    public function toDatabase(object $notifiable): array
    {
        return ['event' => $this->event, 'title' => $this->title, 'message' => $this->message, 'url' => $this->url, ...($this->reminderKey ? ['reminder_key' => $this->reminderKey] : []), ...($this->simulated ? ['simulated' => true] : []), ...$this->context];
    }
}
