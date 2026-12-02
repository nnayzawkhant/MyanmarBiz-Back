<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class BusinessEventEmailNotification extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * @param  array<string, mixed>  $context
     */
    public function __construct(
        public readonly string $event,
        public readonly string $title,
        public readonly string $message,
        public readonly ?int $shopId = null,
        public readonly ?string $url = null,
        public readonly array $context = [],
    ) {
        $this->onQueue('notifications');
        $this->afterCommit = true;
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return is_string($notifiable->email ?? null) && trim($notifiable->email) !== ''
            ? ['mail']
            : [];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)
            ->subject($this->title)
            ->greeting('Hello '.($notifiable->name ?? 'there').',')
            ->line($this->message);

        if ($this->url !== null) {
            $mail->action('View details', url($this->url));
        }

        return $mail->line('You received this message from MyanmarBiz.');
    }
}
