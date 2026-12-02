<?php

namespace App\Notifications;

use Illuminate\Notifications\Notification;

class BusinessEventNotification extends Notification
{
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
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /** @return array<string, mixed> */
    public function toDatabase(object $notifiable): array
    {
        return [
            'event' => $this->event,
            'title' => $this->title,
            'message' => $this->message,
            'shop_id' => $this->shopId,
            'url' => $this->url,
            'context' => $this->context,
        ];
    }
}
