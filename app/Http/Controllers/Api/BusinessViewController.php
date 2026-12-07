<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\BusinessView;
use Illuminate\Http\Request;

class BusinessViewController extends Controller
{
    // POST /api/businesses/{id}/views : compte une visite ou un clic de contact (route publique)
    // Corps : { "type": "view" | "call" | "message" }
    public function store(Request $request, $id)
    {
        $data = $request->validate([
            'type' => ['required', 'in:view,call,message'],
        ]);

        // Seules les fiches publiques sont comptées
        $business = Business::where('status', 'approved')->find($id);
        if (!$business) {
            return response()->json(['message' => 'Commerce introuvable.'], 404);
        }

        // Route publique : on lit l'utilisateur seulement s'il envoie un jeton valide
        $user = $request->user('sanctum');

        // Les visites du propriétaire sur sa propre fiche ne comptent pas
        if ($user && (int) $business->owner_id === (int) $user->id) {
            return response()->noContent();
        }

        BusinessView::create([
            'business_id' => $business->id,
            'user_id'     => $user?->id,
            'type'        => $data['type'],
        ]);

        return response()->noContent();
    }
}
