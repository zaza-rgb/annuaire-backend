<?php

namespace App\Services\Sms;

use Illuminate\Support\Facades\Log;

/**
 * Pilote local : n'envoie rien, écrit le SMS dans storage/logs/laravel.log.
 */
class LogSmsGateway implements SmsGateway
{
    public function send(string $to, string $message): void
    {
        Log::info("[SMS] vers {$to} : {$message}");
    }
}
