<?php

namespace App\Notifications;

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
        return ['database'];
    }

    public function toDatabase(object $notifiable): array
    {
        return [
            'kind' => $this->kind,
            'values' => $this->values,
        ];
    }
}