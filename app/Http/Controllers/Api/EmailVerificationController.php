<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\URL;

class EmailVerificationController extends Controller
{
    // GET /api/v1/email/verify/{id}/{hash} : lien reçu par e-mail (public, signé).
    // Redirige toujours vers le front : /verify-email?status=success|invalid|expired
    public function verify(Request $request, string $id, string $hash): RedirectResponse
    {
        if (! URL::hasCorrectSignature($request)) {
            return $this->back('invalid');
        }

        if (! URL::signatureHasNotExpired($request)) {
            return $this->back('expired');
        }

        $user = User::find($id);

        if (! $user || ! hash_equals(sha1($user->getEmailForVerification()), $hash)) {
            return $this->back('invalid');
        }

        if (! $user->hasVerifiedEmail()) {
            $user->markEmailAsVerified();
        }

        return $this->back('success');
    }

    // POST /api/v1/email/verification-notification : renvoyer le lien (jeton, 6 par heure)
    public function resend(Request $request): JsonResponse
    {
        $user = $request->user();

        if ($user->hasVerifiedEmail()) {
            return response()->json([
                'message' => 'E-mail déjà vérifié.',
                'email_verified' => true,
            ]);
        }

        try {
            $user->sendEmailVerificationNotification();
        } catch (\Throwable $e) {
            Log::error("Échec de l'envoi du lien de vérification", [
                'user_id' => $user->id,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'message' => "Impossible d'envoyer le lien pour le moment.",
            ], 503);
        }

        return response()->json(['message' => 'Lien de vérification envoyé.']);
    }

    private function back(string $status): RedirectResponse
    {
        return redirect()->away(config('afroponte.frontend_url').'/verify-email?status='.$status);
    }
}
