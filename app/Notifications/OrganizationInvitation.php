<?php

namespace App\Notifications;

use App\Models\Invitation;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * The email with the invitation link, sent to an address that may not have an account yet.
 */
class OrganizationInvitation extends Notification
{
    public function __construct(public Invitation $invitation) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $organization = $this->invitation->organization->name;

        return (new MailMessage)
            ->subject("Invitation à rejoindre {$organization}")
            ->greeting('Bonjour,')
            ->line(sprintf(
                '%s vous invite à rejoindre %s en tant que %s.',
                $this->invitation->inviter->name ?? 'Un administrateur',
                $organization,
                mb_strtolower($this->invitation->role->label()),
            ))
            ->action('Voir l’invitation', $this->invitation->url())
            ->line(sprintf(
                'Le lien est valable jusqu’au %s. Connectez-vous ou créez un compte avec cette adresse email pour l’accepter.',
                $this->invitation->expires_at->translatedFormat('j F Y'),
            ));
    }
}
