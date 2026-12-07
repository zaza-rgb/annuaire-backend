<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lot C : un commerçant ne peut créer une fiche que si son e-mail est vérifié
 * et si son profil est complet (Google Authenticator reste facultatif).
 * Sinon : 403 « verification_required » avec la liste de ce qui manque.
 */
class EnsureMerchantCanCreateBusiness
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user) {
            $missing = $user->missingForBusiness();

            if ($missing !== []) {
                return response()->json([
                    'message' => "Avant de créer une fiche, termine ces étapes.",
                    'code' => 'verification_required',
                    'missing' => $missing,
                ], 403);
            }
        }

        return $next($request);
    }
}
