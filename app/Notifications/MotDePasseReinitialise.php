<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Lot U (C4, U-6) : avertissement envoyé au titulaire du compte après une
 * réinitialisation de son mot de passe par e-mail, pour qu'une
 * réinitialisation qu'il n'a pas demandée soit signalée. Ne contient jamais
 * le mot de passe.
 */
class MotDePasseReinitialise extends Notification
{
    use Queueable;

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('GESTOK : votre mot de passe a été réinitialisé')
            ->greeting('Bonjour,')
            ->line('Le mot de passe de votre compte GESTOK vient d’être réinitialisé à l’aide d’un lien envoyé à cette adresse.')
            ->line('Si vous n’êtes pas à l’origine de cette opération, prévenez immédiatement votre administrateur.')
            ->salutation('GESTOK');
    }
}
