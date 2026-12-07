<?php

namespace App\Services\TwoFactor;

use App\Models\User;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

// Code de connexion à 6 chiffres envoyé par e-mail.
class EmailCodeService
{
    public const CODE_MINUTES = 10;

    public function newCode(): string
    {
        return str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    }

    public function send(User $user, string $code): void
    {
        [$subject, $body] = $this->texts($user, $code);

        Mail::raw($body, function ($message) use ($user, $subject) {
            $message->to($user->email)->subject($subject);
        });
    }

    // b***@gmail.com : montre où le code a été envoyé sans révéler l'adresse entière.
    public function mask(string $email): string
    {
        $name = Str::before($email, '@');
        $domain = Str::after($email, '@');

        return mb_substr($name, 0, 1).str_repeat('*', max(2, mb_strlen($name) - 1)).'@'.$domain;
    }

    // Message dans la langue du compte (portugais par défaut).
    private function texts(User $user, string $code): array
    {
        $lang = $user->language?->code;
        $minutes = self::CODE_MINUTES;

        return match ($lang) {
            'fr' => [
                'Ton code de connexion AfroPonte',
                "Ton code de connexion AfroPonte est : {$code}\n\nIl est valable {$minutes} minutes. Si tu n'as pas demandé ce code, ignore ce message et change ton mot de passe.",
            ],
            'en' => [
                'Your AfroPonte login code',
                "Your AfroPonte login code is: {$code}\n\nIt is valid for {$minutes} minutes. If you did not request this code, ignore this message and change your password.",
            ],
            default => [
                'Seu código de acesso ao AfroPonte',
                "Seu código de acesso ao AfroPonte é: {$code}\n\nEle é válido por {$minutes} minutos. Se você não pediu este código, ignore esta mensagem e troque sua senha.",
            ],
        };
    }
}
