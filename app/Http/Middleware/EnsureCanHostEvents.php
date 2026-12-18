<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lot H : les routes d'événements partagées (POST /events, POST /events/{id}/broadcast)
 * sont ouvertes au compte Organisateur et au compte Entreprise (rôle merchant).
 * Les autres rôles reçoivent 403, comme avec role:organizer.
 */
class EnsureCanHostEvents
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (!$user || !$user->canHostEvents()) {
            return response()->json([
                'message' => 'Seuls les comptes Organisateur et Entreprise peuvent gérer des événements.',
                'code'    => 'event_host_required',
            ], 403);
        }

        return $next($request);
    }
}
