<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Queue\Attributes\Backoff;
use Illuminate\Queue\Attributes\FailOnTimeout;
use Illuminate\Queue\Attributes\MaxExceptions;
use Illuminate\Queue\Attributes\Timeout;
use Illuminate\Queue\Attributes\Tries;

#[Backoff([15, 60, 300, 900])]
#[FailOnTimeout]
#[MaxExceptions(3)]
#[Timeout(50)]
#[Tries(5)]
class AffiliateApprovedNotification extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public function __construct()
    {
        $this->afterCommit();
    }

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Seu cadastro de afiliado foi aprovado')
            ->view(['emails.affiliate-approved', 'emails.affiliate-approved-text'], [
                'name' => $notifiable->name,
                'portalUrl' => rtrim((string) config('app.url'), '/').'/afiliados',
            ]);
    }
}
