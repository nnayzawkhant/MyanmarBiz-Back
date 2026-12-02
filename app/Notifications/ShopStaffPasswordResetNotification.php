<?php

namespace App\Notifications;

use App\Models\Shop;
use App\Support\ShopOwnerPortalUrl;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class ShopStaffPasswordResetNotification extends Notification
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
        $url = ShopOwnerPortalUrl::to($this->shop, '/shop-owner/reset-password', [
            'token' => $this->token,
            'email' => $notifiable->email,
        ]);

        return (new MailMessage)
            ->subject('Reset your MyanmarBiz password')
            ->greeting('Password reset requested.')
            ->line('Use the link below to set a new password for your account.')
            ->action('Reset password', $url)
            ->line('If you did not request this change, you can ignore this email.');
    }
}
