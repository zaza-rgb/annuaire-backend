<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\Photo;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class BusinessController extends Controller
{
    // GET /api/admin/businesses?status=all|pending|approved|rejected|new_photos
    public function index(Request $request)
    {
        $request->validate([
            'status'   => 'nullable|in:all,pending,approved,rejected,new_photos',
            'per_page' => 'nullable|integer|min:1|max:50',
        ]);

        $status = $request->input('status', 'all');

        $query = Business::query()
            ->with([
                'category',
                'country',
                'languages',
                'openingHours',
                'owner',
                'proposer',
                // Uniquement les photos de la fiche, pas celles des avis
                'photos' => fn ($q) => $q->whereNull('review_id')->orderBy('id'),
            ])
            ->withCount(['photos as pending_photos_count' => $this->photosEnAttente()]);

        if ($status === 'new_photos') {
            // Fiche déjà validée avec au moins une photo en attente
            $query->where('status', 'approved')
                  ->whereHas('photos', $this->photosEnAttente());
        } elseif ($status !== 'all') {
            $query->where('status', $status);
        }

        // Les plus récentes d'abord, avec un tri stable pour la pagination
        return $query->latest()->latest('id')->paginate($request->integer('per_page', 10));
    }

    // PATCH /api/admin/businesses/{id}/status : valider ou refuser une fiche
    public function updateStatus(Request $request, $id)
    {
        $business = Business::findOrFail($id);

        $data = $request->validate([
            'status' => ['required', 'in:approved,rejected'],
        ]);

        DB::transaction(function () use ($business, $data) {
            $business->status = $data['status'];
            $business->save();

            // Valider la fiche valide aussi ses photos en attente (hors photos d'avis).
            // Refuser la fiche ne touche pas aux photos.
            if ($data['status'] === 'approved') {
                Photo::where('business_id', $business->id)
                    ->whereNull('review_id')
                    ->where('status', 'pending')
                    ->update(['status' => 'approved']);
            }
        });

        // Renvoie la fiche avec ses photos et le compteur à jour
        return response()->json(
            $business
                ->load(['photos' => fn ($q) => $q->whereNull('review_id')->orderBy('id')])
                ->loadCount(['photos as pending_photos_count' => $this->photosEnAttente()])
        );
    }

    /**
     * Filtre réutilisable : photos de la fiche (hors photos d'avis) encore en attente.
     */
    private function photosEnAttente(): \Closure
    {
        return fn ($q) => $q->whereNull('review_id')->where('status', 'pending');
    }
}