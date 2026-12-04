<?php

namespace App\Notifications;

use App\Actions\Stations\InviteStationMember;
use App\Models\StationInvitation;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\URL;

/**
 * Mandatory transactional e-mail carrying the signed station invitation link.
 */
class StationInvitationNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public StationInvitation $invitation)
    {
        $this->afterCommit();
    }

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $stationName = $this->invitation->station->name;
        $url = URL::temporarySignedRoute(
            'invitations.show',
            $this->invitation->expires_at,
            ['station_invitation' => $this->invitation->id],
        );

        return (new MailMessage)
            ->subject("Invitation à rejoindre {$stationName}")
            ->greeting('Vous avez reçu une invitation Kizai')
            ->line("Rejoignez {$stationName} pour planifier et gérer le matériel de production.")
            ->action('Consulter l’invitation', $url)
            ->line($this->expiryLine());
    }

    /**
     * Validity sentence matching the configured expiry (`stations.invitation_expiry_days`).
     */
    private function expiryLine(): string
    {
        $days = InviteStationMember::expiryDays();

        return $days === 1
            ? 'Cette invitation expire dans un jour.'
            : "Cette invitation expire dans {$days} jours.";
    }
}
