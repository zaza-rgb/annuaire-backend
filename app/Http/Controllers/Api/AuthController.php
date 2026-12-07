<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\TwoFactor\EmailCodeService;
use App\Services\TwoFactor\TwoFactorService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class AuthController extends Controller
{
    private const CHALLENGE_MINUTES = 10;
    private const CHALLENGE_MAX_ATTEMPTS = 5;
    private const EMAIL_MAX_SENDS = 5;
    private const EMAIL_RESEND_SECONDS = 60;

    public function register(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|email|max:255|unique:users,email',
            'password' => 'required|string|min:8|confirmed',
            'phone' => 'nullable|string|max:20',
            'language_id' => 'required|exists:languages,id',
            'account_type' => 'required|in:user,merchant,organizer',
        ]);

        $user = User::create([
            'name' => $data['name'],
            'email' => $data['email'],
            'password' => $data['password'],
            'phone' => $data['phone'] ?? null,
            'language_id' => $data['language_id'],
        ]);

        // Le rôle et le statut sont fixés ici, par le serveur : jamais « admin » depuis un formulaire.
        $user->role = $data['account_type'];
        $user->status = $data['account_type'] === 'organizer' ? 'pending' : 'active';
        $user->save();
        $user->refresh();

        // Commerçants et organisateurs : lien de vérification de l'e-mail.
        if (in_array($user->role, ['merchant', 'organizer'], true)) {
            $this->sendVerificationLink($user);
        }

        // Un organisateur doit être validé par l'administrateur avant de se connecter.
        if ($user->status === 'pending') {
            return response()->json([
                'message' => 'Compte créé. Il sera activé après validation par un administrateur.',
                'user' => $this->userData($user),
            ], 201);
        }

        $token = $user->createToken('auth_token')->plainTextToken;

        return response()->json(['user' => $this->userData($user), 'token' => $token], 201);
    }

    public function login(Request $request, EmailCodeService $emailCode)
    {
        $data = $request->validate([
            'email' => 'required|email',
            'password' => 'required|string',
        ]);

        $user = User::where('email', $data['email'])->first();

        if (! $user || ! Hash::check($data['password'], $user->password)) {
            throw ValidationException::withMessages([
                'email' => ['Identifiants incorrects.'],
            ]);
        }

        if ($user->status === 'pending') {
            return response()->json(['message' => 'Compte en attente de validation.'], 403);
        }

        if ($user->status !== 'active') {
            return response()->json(['message' => 'Compte suspendu.'], 403);
        }

        // Deuxième étape : code envoyé par e-mail (par défaut) ou code de Google Authenticator.
        $method = $user->loginSecondFactor();
        if ($method !== null) {
            return $this->startChallenge($user, $method, $emailCode);
        }

        $token = $user->createToken('auth_token')->plainTextToken;

        return response()->json(['user' => $this->userData($user), 'token' => $token]);
    }

    // POST /api/v1/two-factor/challenge : deuxième étape de la connexion
    public function twoFactorChallenge(Request $request, TwoFactorService $twoFactor)
    {
        $data = $request->validate([
            'two_factor_token' => 'required|string|size:64',
            'code' => 'nullable|digits:6',
            'recovery_code' => 'nullable|string|max:32',
        ]);

        $key = 'two_factor_login:'.$data['two_factor_token'];
        $payload = Cache::get($key);
        $user = $payload ? User::find($payload['user_id']) : null;
        $method = $payload['method'] ?? 'totp';

        if (! $payload || ! $user || $user->status !== 'active' || $user->loginSecondFactor() !== $method) {
            Cache::forget($key);

            return response()->json(['message' => 'Session expirée. Reconnecte-toi.'], 422);
        }

        $failure = 'Code incorrect.';

        if ($method === 'email') {
            if (empty($data['code'])) {
                throw ValidationException::withMessages(['code' => ['Saisis le code reçu par e-mail.']]);
            }

            if (($payload['code_expires_at'] ?? 0) < now()->timestamp) {
                $ok = false;
                $failure = 'Code expiré. Demande un nouveau code.';
            } else {
                $ok = ! empty($payload['code_hash']) && Hash::check($data['code'], $payload['code_hash']);
            }
        } else {
            if (empty($data['code']) && empty($data['recovery_code'])) {
                throw ValidationException::withMessages([
                    'code' => ['Saisis le code de ton application ou un code de secours.'],
                ]);
            }

            $ok = ! empty($data['code'])
                ? $twoFactor->verifyCode($user, $data['code'])
                : $twoFactor->useRecoveryCode($user, $data['recovery_code']);
        }

        if (! $ok) {
            $payload['attempts']++;

            if ($payload['attempts'] >= self::CHALLENGE_MAX_ATTEMPTS) {
                Cache::forget($key);

                throw ValidationException::withMessages([
                    'code' => ['Trop d\'essais. Reconnecte-toi.'],
                ]);
            }

            Cache::put($key, $payload, max(1, $payload['expires_at'] - now()->timestamp));

            throw ValidationException::withMessages(['code' => [$failure]]);
        }

        Cache::forget($key);

        // Recevoir et taper le code prouve que l'adresse e-mail est bien celle de la personne.
        if ($method === 'email' && ! $user->hasVerifiedEmail()) {
            $user->markEmailAsVerified();
        }

        $token = $user->createToken('auth_token')->plainTextToken;

        return response()->json(['user' => $this->userData($user), 'token' => $token]);
    }

    // POST /api/v1/two-factor/resend : renvoyer le code par e-mail (1 par minute, 5 au maximum)
    public function twoFactorResend(Request $request, EmailCodeService $emailCode)
    {
        $data = $request->validate([
            'two_factor_token' => 'required|string|size:64',
        ]);

        $key = 'two_factor_login:'.$data['two_factor_token'];
        $payload = Cache::get($key);
        $user = $payload ? User::find($payload['user_id']) : null;

        if (! $payload || ! $user || ($payload['method'] ?? '') !== 'email'
            || $user->status !== 'active' || $user->loginSecondFactor() !== 'email') {
            Cache::forget($key);

            return response()->json(['message' => 'Session expirée. Reconnecte-toi.'], 422);
        }

        if ($payload['sends'] >= self::EMAIL_MAX_SENDS) {
            return response()->json(['message' => 'Trop de codes demandés. Reconnecte-toi plus tard.'], 429);
        }

        $wait = ($payload['last_sent_at'] + self::EMAIL_RESEND_SECONDS) - now()->timestamp;
        if ($wait > 0) {
            return response()->json(
                ['message' => 'Patiente avant de demander un nouveau code.'],
                429,
                ['Retry-After' => $wait]
            );
        }

        try {
            $payload = $this->sendEmailCode($user, $payload, $emailCode);
        } catch (Throwable $e) {
            report($e);

            return response()->json(['message' => "Impossible d'envoyer le code par e-mail pour le moment."], 503);
        }

        Cache::put($key, $payload, max(1, $payload['expires_at'] - now()->timestamp));

        return response()->json(['message' => 'Nouveau code envoyé.']);
    }

    public function me(Request $request)
    {
        return response()->json($this->userData($request->user()));
    }

    public function logout(Request $request)
    {
        $request->user()->currentAccessToken()->delete();

        return response()->json(['message' => 'Déconnexion réussie.']);
    }

    private function userData(User $user): array
    {
        return array_merge(
            $user->only(['id', 'name', 'email', 'phone', 'role', 'status', 'language_id']),
            [
                'email_verified' => $user->hasVerifiedEmail(),
                'two_factor_available' => $user->canUseTwoFactor(),   // Google Authenticator possible
                'two_factor_enabled' => $user->hasTwoFactorEnabled(), // Google Authenticator activé
                'two_factor_method' => $user->loginSecondFactor(),    // 'totp', 'email' ou null
                'second_factor_active' => $user->hasSecondFactor(),
                'profile_complete' => $user->hasCompleteProfile(),
            ]
        );
    }

    // Prépare la deuxième étape de la connexion et renvoie le jeton temporaire.
    private function startChallenge(User $user, string $method, EmailCodeService $emailCode)
    {
        $payload = [
            'user_id' => $user->id,
            'method' => $method,
            'attempts' => 0,
            'expires_at' => now()->addMinutes(self::CHALLENGE_MINUTES)->timestamp,
            'sends' => 0,
            'last_sent_at' => 0,
            'code_hash' => null,
            'code_expires_at' => 0,
        ];

        if ($method === 'email') {
            try {
                $payload = $this->sendEmailCode($user, $payload, $emailCode);
            } catch (Throwable $e) {
                report($e);

                return response()->json(['message' => "Impossible d'envoyer le code par e-mail pour le moment."], 503);
            }
        }

        $token = Str::random(64);
        Cache::put('two_factor_login:'.$token, $payload, now()->addMinutes(self::CHALLENGE_MINUTES));

        $response = [
            'two_factor_required' => true,
            'two_factor_token' => $token,
            'method' => $method,
        ];

        if ($method === 'email') {
            $response['email_hint'] = $emailCode->mask($user->email);
        }

        return response()->json($response);
    }

    // Envoie un nouveau code par e-mail et renvoie l'état mis à jour du jeton temporaire.
    private function sendEmailCode(User $user, array $payload, EmailCodeService $emailCode): array
    {
        $code = $emailCode->newCode();
        $emailCode->send($user, $code);

        $payload['code_hash'] = Hash::make($code);
        $payload['code_expires_at'] = now()->addMinutes(EmailCodeService::CODE_MINUTES)->timestamp;
        $payload['sends']++;
        $payload['last_sent_at'] = now()->timestamp;

        return $payload;
    }

    // Un échec d'envoi de l'e-mail ne doit pas empêcher la création du compte.
    private function sendVerificationLink(User $user): void
    {
        try {
            $user->sendEmailVerificationNotification();
        } catch (Throwable $e) {
            report($e);
        }
    }
}
