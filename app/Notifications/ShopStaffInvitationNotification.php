<?php

namespace App\Notifications;

use App\Models\Shop;
use App\Support\ShopOwnerPortalUrl;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class ShopStaffInvitationNotification extends Notification
{
    use Queueable;

    public function __construct(
        private readonly Shop $shop,
        public readonly string $token,
    ) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $url = ShopOwnerPortalUrl::to($this->shop, '/shop-owner/invitation', [
            'token' => $this->token,
            'email' => $notifiable->email,
        ]);

        return (new MailMessage)
            ->subject("Invitation to join {$this->shop->name}")
            ->greeting("You have been invited to {$this->shop->name}.")
            ->line('Accept the invitation to access the shop owner portal.')
            ->action('Accept invitation', $url)
            ->line('This invitation expires in 48 hours. If you did not expect this invitation, you can ignore this email.');
    }
}
