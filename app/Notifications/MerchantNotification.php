<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class MerchantNotification extends Notification
{
    public const KINDS = [
        'review_created',
        'business_approved',
        'business_rejected',
        'photo_approved',
        'photo_rejected',
        'claim_approved',
        'claim_rejected',
        'event_approved',
        'event_rejected',
        'event_complement_requested',
        'event_unpublished',
        'organizer_verified',
    ];

    /**
     * On enregistre le type (kind) et les valeurs, jamais le texte :
     * le front traduit le message dans la langue de l'utilisateur.
     */
    public function __construct(public string $kind, public array $values = [])
    {
    }

    public function via(object $notifiable): array
    {
        // E-mail seulement pour les notifications de l'organisateur
        return isset(self::MAILS[$this->kind]) ? ['database', 'mail'] : ['database'];
    }

    private const MAILS = [
        'event_approved'             => 'Ton événement « :title » est validé.',
        'event_rejected'             => 'Ton événement « :title » a été refusé.',
        'event_complement_requested' => 'Un complément est demandé pour « :title ».',
        'event_unpublished'          => 'Ton événement « :title » a été dépublié.',
        'organizer_verified'         => 'Ton organisation a reçu le badge « vérifié ».',
    ];

    public function toMail(object $notifiable): MailMessage
    {
        $text = str_replace(':title', $this->values['title'] ?? '', self::MAILS[$this->kind]);

        $mail = (new MailMessage)
            ->subject('AfroPonte : ' . $text)
            ->greeting('Bonjour ' . $notifiable->name . ',')
            ->line($text);

        if (!empty($this->values['reason'])) {
            $mail->line('Motif : ' . $this->values['reason']);
        }

        return $mail->salutation("L'équipe AfroPonte");
    }

    public function toDatabase(object $notifiable): array
    {
        return [
            'kind' => $this->kind,
            'values' => $this->values,
        ];
    }
}