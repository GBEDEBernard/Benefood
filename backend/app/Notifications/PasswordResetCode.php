<?php

namespace App\Notifications;

use App\Services\OtpService;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Envoie par e-mail le code OTP de réinitialisation du mot de passe.
 */
class PasswordResetCode extends Notification
{
    use Queueable;

    public function __construct(public readonly string $code) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Réinitialisation de votre mot de passe Béninfood')
            ->greeting('Bonjour '.$notifiable->name.',')
            ->line('Vous avez demandé à réinitialiser le mot de passe de votre compte Béninfood.')
            ->line('Voici votre code de vérification :')
            ->line('**'.$this->code.'**')
            ->line('Ce code est valable pendant '.OtpService::TTL_MINUTES.' minutes et ne peut être utilisé qu’une seule fois.')
            ->line('Si vous n’êtes pas à l’origine de cette demande, ignorez simplement cet e-mail : votre mot de passe reste inchangé.')
            ->salutation('L’équipe Béninfood');
    }
}
