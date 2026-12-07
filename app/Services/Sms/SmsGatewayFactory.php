<?php

namespace App\Services\Sms;

use RuntimeException;

class SmsGatewayFactory
{
    public static function make(): SmsGateway
    {
        $driver = config('afroponte.sms.driver', 'log');

        return match ($driver) {
            'log' => new LogSmsGateway(),
            // Pilote réel : à ajouter ici quand le fournisseur SMS sera choisi.
            default => throw new RuntimeException("Pilote SMS « {$driver} » non configuré."),
        };
    }
}
