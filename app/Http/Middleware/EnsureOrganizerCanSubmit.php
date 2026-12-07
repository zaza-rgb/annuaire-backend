<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lot B : un organisateur ne peut soumettre un événement que si son e-mail est vérifié,
 * s'il a une double authentification en place et si son profil est complet.
 * Sinon : 403 « verification_required » avec la liste de ce qui manque.
 *
 * Lot D : avec le paramètre « allow-drafts » (route POST /events seulement),
 * un brouillon ("draft": true) passe sans ces vérifications, car il ne part pas
 * en validation. La route POST /organizer/events/{id}/submit utilise le middleware
 * sans paramètre : le blocage s'y applique toujours, quel que soit le corps envoyé.
 * Un compte encore en attente est refusé avant, par limit.pending (account_pending).
 */
class EnsureOrganizerCanSubmit
{
    public function handle(Request $request, Closure $next, ?string $mode = null): Response
    {
        if ($mode === 'allow-drafts' && $request->boolean('draft')) {
            return $next($request);
        }

        $user = $request->user();

        if ($user) {
            $missing = $user->missingForSubmission();

            if ($missing !== []) {
                return response()->json([
                    'message' => "Avant de soumettre un événement, termine ces étapes.",
                    'code' => 'verification_required',
                    'missing' => $missing,
                ], 403);
            }
        }

        return $next($request);
    }
}
