<?php

namespace App\Services\Sms;

interface SmsGateway
{
    /**
     * Envoie un SMS. Lance une exception si l'envoi échoue.
     *
     * @param  string  $to  Numéro au format international (E.164), par exemple +22890279327
     */
    public function send(string $to, string $message): void;
}
