<?php

namespace App\Services\TwoFactor;

use App\Models\User;
use Illuminate\Support\Str;
use PragmaRX\Google2FA\Google2FA;

class TwoFactorService
{
    private const RECOVERY_CODES_COUNT = 8;

    private Google2FA $google2fa;

    public function __construct()
    {
        $this->google2fa = new Google2FA();
    }

    public function newSecret(): string
    {
        return $this->google2fa->generateSecretKey(32);
    }

    // Adresse otpauth:// que le front transforme en QR code.
    public function otpauthUrl(User $user, string $secret): string
    {
        return $this->google2fa->getQRCodeUrl(config('afroponte.app_name'), $user->email, $secret);
    }

    // Vérifie un code à 6 chiffres. Un code déjà utilisé est refusé.
    public function verifyCode(User $user, string $code): bool
    {
        if (! $user->two_factor_secret) {
            return false;
        }

        $step = $this->google2fa->verifyKeyNewer($user->two_factor_secret, $code, $user->two_factor_last_step);

        if (! $step) {
            return false;
        }

        $user->forceFill(['two_factor_last_step' => $step])->save();

        return true;
    }

    /** @return array<int, string> codes en clair : à montrer une seule fois */
    public function generateRecoveryCodes(): array
    {
        $codes = [];
        for ($i = 0; $i < self::RECOVERY_CODES_COUNT; $i++) {
            $codes[] = Str::lower(Str::random(5)).'-'.Str::lower(Str::random(5));
        }

        return $codes;
    }

    // Seuls les hachages sont enregistrés.
    public function hashCodes(array $codes): array
    {
        return array_map(fn ($c) => hash('sha256', Str::lower(trim($c))), $codes);
    }

    // Un code de secours ne sert qu'une fois.
    public function useRecoveryCode(User $user, string $code): bool
    {
        $hash = hash('sha256', Str::lower(trim($code)));
        $stored = $user->two_factor_recovery_codes ?? [];

        foreach ($stored as $i => $candidate) {
            if (hash_equals($candidate, $hash)) {
                unset($stored[$i]);
                $user->forceFill(['two_factor_recovery_codes' => array_values($stored)])->save();

                return true;
            }
        }

        return false;
    }
}
