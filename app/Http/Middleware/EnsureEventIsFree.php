<?php

namespace App\Http\Middleware;

use App\Models\Event;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lot G : l'inscription directe (POST /events/{id}/registrations) est réservée aux événements gratuits.
 * Pour un événement payant, on passe par le choix d'un billet et le paiement (POST /events/{id}/checkout) : 409 payment_required.
 */
class EnsureEventIsFree
{
    public function handle(Request $request, Closure $next): Response
    {
        $event = Event::find($request->route('id'));

        if ($event && !$event->is_free) {
            return response()->json([
                'message' => "Cet événement est payant : choisissez un billet.",
                'code'    => 'payment_required',
            ], 409);
        }

        return $next($request);
    }
}
