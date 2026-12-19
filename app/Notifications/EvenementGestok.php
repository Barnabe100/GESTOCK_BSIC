<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Lot L2 (A-30) : notification interne d'un événement GESTOK (demande,
 * commande, inventaire, relance). Canal « database » toujours ; courriel en
 * option (GESTOK_NOTIFICATIONS_COURRIEL=true et SMTP configuré). Le message
 * ne contient qu'un résumé et un lien : la page cible applique ses propres
 * contrôles d'accès.
 */
class EvenementGestok extends Notification
{
    use Queueable;

    public function __construct(
        public readonly string $categorie,
        public readonly string $titre,
        public readonly string $message,
        public readonly ?string $url = null,
        public readonly ?string $cle = null,
    ) {
    }

    public function via(object $notifiable): array
    {
        return config('gestok.notifications.courriel') && ! empty($notifiable->email) ? ['database', 'mail'] : ['database'];
    }

    public function toArray(object $notifiable): array
    {
        return ['categorie' => $this->categorie, 'titre' => $this->titre, 'message' => $this->message, 'url' => $this->url, 'cle' => $this->cle];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)->subject('GESTOK : '.$this->titre)->greeting('Bonjour,')->line($this->message);

        return $this->url ? $mail->action('Ouvrir dans GESTOK', $this->url) : $mail;
    }
}
