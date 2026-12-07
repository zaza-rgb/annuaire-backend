<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PhoneVerification;
use App\Models\User;
use App\Services\Sms\SmsGatewayFactory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Throwable;

class PhoneVerificationController extends Controller
{
    private const CODE_TTL_MINUTES = 10;
    private const MAX_ATTEMPTS = 5;

    // POST /api/v1/phone/verification-code : envoyer un code SMS à 6 chiffres
    public function send(Request $request): JsonResponse
    {
        $data = $request->validate([
            'phone' => ['required', 'string', 'regex:/^\+[1-9]\d{7,14}$/'],
        ], [
            'phone.regex' => 'Le numéro doit être au format international, par exemple +22890279327.',
        ]);

        $user = $request->user();
        $phone = $data['phone'];

        if ($this->takenByAnotherAccount($user, $phone)) {
            return response()->json(['message' => 'Ce numéro est déjà vérifié sur un autre compte.'], 409);
        }

        if ($user->phone === $phone && $user->hasVerifiedPhone()) {
            return response()->json(['message' => 'Ce numéro est déjà vérifié.', 'phone_verified' => true]);
        }

        $wait = $this->secondsToWait($phone);
        if ($wait > 0) {
            return response()->json(
                ['message' => 'Trop de demandes de code pour ce numéro. Réessaie plus tard.'],
                429,
                ['Retry-After' => $wait]
            );
        }

        // Le numéro saisi devient le numéro du compte ; il reste à vérifier.
        if ($user->phone !== $phone) {
            $user->phone = $phone;
            $user->phone_verified_at = null;
            $user->save();
        }

        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

        // Un seul code valable à la fois : les anciens codes de ce compte sont invalidés.
        PhoneVerification::where('user_id', $user->id)
            ->whereNull('verified_at')
            ->where('expires_at', '>', now())
            ->update(['expires_at' => now()]);

        $verification = PhoneVerification::create([
            'user_id' => $user->id,
            'phone' => $phone,
            'code_hash' => Hash::make($code),
            'expires_at' => now()->addMinutes(self::CODE_TTL_MINUTES),
            'attempts' => 0,
            'sent_at' => now(),
        ]);

        try {
            SmsGatewayFactory::make()->send(
                $phone,
                "AfroPonte : ton code de vérification est {$code}. Il expire dans ".self::CODE_TTL_MINUTES.' minutes.'
            );
        } catch (Throwable $e) {
            report($e);
            $verification->delete();

            return response()->json(['message' => "Impossible d'envoyer le SMS pour le moment."], 503);
        }

        // Le code n'est jamais renvoyé dans la réponse.
        return response()->json([
            'message' => 'Code envoyé par SMS.',
            'expires_in' => self::CODE_TTL_MINUTES * 60,
        ]);
    }

    // POST /api/v1/phone/verify : confirmer le code reçu par SMS
    public function verify(Request $request): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'digits:6'],
        ]);

        $user = $request->user();

        $verification = $user->phone === null ? null : PhoneVerification::where('user_id', $user->id)
            ->where('phone', $user->phone)
            ->whereNull('verified_at')
            ->latest('id')
            ->first();

        if (! $verification) {
            throw ValidationException::withMessages([
                'code' => ['Aucun code en attente. Demande un nouveau code.'],
            ]);
        }

        if ($verification->attempts >= self::MAX_ATTEMPTS) {
            throw ValidationException::withMessages([
                'code' => ['Code invalidé après trop d\'essais. Demande un nouveau code.'],
            ]);
        }

        if ($verification->expires_at->isPast()) {
            throw ValidationException::withMessages([
                'code' => ['Code expiré. Demande un nouveau code.'],
            ]);
        }

        if (! Hash::check($data['code'], $verification->code_hash)) {
            $verification->increment('attempts');
            $left = self::MAX_ATTEMPTS - $verification->attempts;

            throw ValidationException::withMessages([
                'code' => [$left > 0
                    ? "Code incorrect. Il te reste {$left} essai(s)."
                    : 'Code invalidé après trop d\'essais. Demande un nouveau code.'],
            ]);
        }

        if ($this->takenByAnotherAccount($user, $user->phone)) {
            return response()->json(['message' => 'Ce numéro est déjà vérifié sur un autre compte.'], 409);
        }

        DB::transaction(function () use ($verification, $user) {
            $verification->update(['verified_at' => now()]);
            $user->phone_verified_at = now();
            $user->save();
        });

        return response()->json([
            'message' => 'Téléphone vérifié.',
            'phone_verified' => true,
        ]);
    }

    // Un numéro vérifié ne peut appartenir qu'à un seul compte.
    private function takenByAnotherAccount(User $user, string $phone): bool
    {
        return User::where('phone', $phone)
            ->whereNotNull('phone_verified_at')
            ->where('id', '!=', $user->id)
            ->exists();
    }

    // Limites par numéro : 1 par minute, 5 par heure, 10 par jour. Renvoie 0 si l'envoi est permis.
    private function secondsToWait(string $phone): int
    {
        $rows = PhoneVerification::where('phone', $phone)
            ->where('sent_at', '>', now()->subDay())
            ->orderBy('sent_at')
            ->get();

        $waits = [];

        $last = $rows->last();
        if ($last && $last->sent_at->gt(now()->subMinute())) {
            $waits[] = $last->sent_at->copy()->addMinute()->timestamp - now()->timestamp;
        }

        $hour = $rows->filter(fn ($r) => $r->sent_at->gt(now()->subHour()))->values();
        if ($hour->count() >= 5) {
            $waits[] = $hour[$hour->count() - 5]->sent_at->copy()->addHour()->timestamp - now()->timestamp;
        }

        if ($rows->count() >= 10) {
            $waits[] = $rows[$rows->count() - 10]->sent_at->copy()->addDay()->timestamp - now()->timestamp;
        }

        return $waits === [] ? 0 : max(1, max($waits));
    }
}
