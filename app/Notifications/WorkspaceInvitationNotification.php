<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

final class WorkspaceInvitationNotification extends Notification
{
    public function __construct(public readonly string $workspaceName) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Convite de espaço de trabalho — Fluxo Repasse')
            ->greeting('Você recebeu um convite!')
            ->line('O espaço '.$this->workspaceName.' convidou você para colaborar.')
            ->line('Entre ou crie sua conta com o mesmo e-mail, confirme o endereço e aceite o convite em Espaços de trabalho.')
            ->action('Acessar Fluxo Repasse', rtrim((string) config('app.frontend_url'), '/').'/auth/login')
            ->line('O convite expira em 7 dias. Nenhuma permissão é concedida até o aceite.');
    }
}
