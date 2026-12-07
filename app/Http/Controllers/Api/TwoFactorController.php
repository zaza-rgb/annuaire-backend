<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\TwoFactor\TwoFactorService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class TwoFactorController extends Controller
{
    public function __construct(private TwoFactorService $twoFactor)
    {
    }

    // POST /api/v1/two-factor/setup : démarrer l'activation (secret + adresse pour le QR code)
    public function setup(Request $request): JsonResponse
    {
        $user = $request->user();

        if (! $user->canUseTwoFactor()) {
            return $this->unavailable();
        }

        if ($user->hasTwoFactorEnabled()) {
            return response()->json(['message' => 'Google Authenticator est déjà activé.'], 409);
        }

        $secret = $this->twoFactor->newSecret();

        $user->forceFill([
            'two_factor_secret' => $secret,
            'two_factor_confirmed_at' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_last_step' => null,
        ])->save();

        return response()->json([
            'secret' => $secret,
            'otpauth_url' => $this->twoFactor->otpauthUrl($user, $secret),
        ]);
    }

    // POST /api/v1/two-factor/confirm : confirmer avec un premier code, reçoit les codes de secours
    public function confirm(Request $request): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'digits:6'],
        ]);

        $user = $request->user();

        if (! $user->canUseTwoFactor()) {
            return $this->unavailable();
        }

        if ($user->hasTwoFactorEnabled()) {
            return response()->json(['message' => 'Google Authenticator est déjà activé.'], 409);
        }

        if (! $user->two_factor_secret) {
            return response()->json(['message' => "Lance d'abord la configuration."], 422);
        }

        if (! $this->twoFactor->verifyCode($user, $data['code'])) {
            throw ValidationException::withMessages(['code' => ['Code incorrect.']]);
        }

        $codes = $this->twoFactor->generateRecoveryCodes();

        $user->forceFill([
            'two_factor_confirmed_at' => now(),
            'two_factor_recovery_codes' => $this->twoFactor->hashCodes($codes),
        ])->save();

        return response()->json([
            'message' => 'Google Authenticator est activé.',
            'two_factor_enabled' => true,
            'recovery_codes' => $codes, // montrés une seule fois
        ]);
    }

    // POST /api/v1/two-factor/disable : désactiver (mot de passe + code)
    public function disable(Request $request): JsonResponse
    {
        $user = $request->user();

        if (! $user->hasTwoFactorEnabled()) {
            return response()->json(['message' => "Google Authenticator n'est pas activé."], 409);
        }

        $this->assertReauthenticated($request, $user);

        $user->forceFill([
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
            'two_factor_last_step' => null,
        ])->save();

        return response()->json(['message' => 'Google Authenticator est désactivé.', 'two_factor_enabled' => false]);
    }

    // POST /api/v1/two-factor/recovery-codes : nouveaux codes de secours (mot de passe + code)
    public function recoveryCodes(Request $request): JsonResponse
    {
        $user = $request->user();

        if (! $user->hasTwoFactorEnabled()) {
            return response()->json(['message' => "Google Authenticator n'est pas activé."], 409);
        }

        $this->assertReauthenticated($request, $user);

        $codes = $this->twoFactor->generateRecoveryCodes();
        $user->forceFill(['two_factor_recovery_codes' => $this->twoFactor->hashCodes($codes)])->save();

        return response()->json(['recovery_codes' => $codes]);
    }

    private function unavailable(): JsonResponse
    {
        return response()->json([
            'message' => 'Google Authenticator est réservé aux comptes commerçant et organisateur.',
        ], 403);
    }

    // Opérations sensibles : mot de passe + code de l'application (ou code de secours).
    private function assertReauthenticated(Request $request, User $user): void
    {
        $data = $request->validate([
            'password' => ['required', 'string'],
            'code' => ['nullable', 'digits:6'],
            'recovery_code' => ['nullable', 'string', 'max:32'],
        ]);

        if (! Hash::check($data['password'], $user->password)) {
            throw ValidationException::withMessages(['password' => ['Mot de passe incorrect.']]);
        }

        if (! empty($data['code'])) {
            $ok = $this->twoFactor->verifyCode($user, $data['code']);
        } elseif (! empty($data['recovery_code'])) {
            $ok = $this->twoFactor->useRecoveryCode($user, $data['recovery_code']);
        } else {
            throw ValidationException::withMessages(['code' => ['Saisis le code de ton application.']]);
        }

        if (! $ok) {
            throw ValidationException::withMessages(['code' => ['Code incorrect.']]);
        }
    }
}
