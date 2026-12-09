<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class AdminLoginCodeNotification extends Notification
{
    public function __construct(#[\SensitiveParameter] public string $code) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $name = data_get($notifiable, 'name');
        $greeting = is_string($name) && trim($name) !== ''
            ? 'Olá, '.trim($name).'!'
            : 'Olá!';

        return (new MailMessage)
            ->subject('Código de acesso ao painel')
            ->greeting($greeting)
            ->line('Use este código para concluir seu acesso administrativo.')
            ->line($this->code)
            ->line('O código expira em 10 minutos. Se você não tentou entrar, ignore esta mensagem.');
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return [];
    }
}
