<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\Photo;
use App\Notifications\MerchantNotification;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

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
                // Uniquement les photos de la fiche, pas celles des avis (la principale d'abord)
                'photos' => fn ($q) => $q->whereNull('review_id')->orderByDesc('is_cover')->orderBy('id'),
            ])
            ->withCount(['photos as pending_photos_count' => $this->photosEnAttente()]);

        if ($status === 'new_photos') {
            // Fiche déjà validée avec au moins une photo en attente
            // (photo de galerie ou nouvelle photo principale)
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

        $previousStatus = $business->status;

        DB::transaction(function () use ($business, $data) {
            $business->status = $data['status'];
            $business->save();

            // Valider la fiche valide aussi ses photos en attente (photo principale et galerie,
            // hors photos d'avis). Refuser la fiche ne touche pas aux photos.
            if ($data['status'] === 'approved') {
                $pendingCovers = Photo::where('business_id', $business->id)
                    ->whereNull('review_id')
                    ->where('is_cover', true)
                    ->where('status', 'pending')
                    ->get();

                Photo::where('business_id', $business->id)
                    ->whereNull('review_id')
                    ->where('status', 'pending')
                    ->update(['status' => 'approved']);

                // Une photo principale validée remplace l'ancienne (cas d'une fiche remise en attente
                // après une modification de son nom ou de son adresse)
                foreach ($pendingCovers as $cover) {
                    $cover->replaceOtherCovers();
                }
            }
        });

        // Notification au propriétaire : seulement si le statut change vraiment
        // et si la fiche a un propriétaire. Une seule notification, photos comprises.
        if ($previousStatus !== $data['status'] && $business->owner_id !== null) {
            try {
                $business->owner?->notify(new MerchantNotification(
                    $data['status'] === 'approved' ? 'business_approved' : 'business_rejected',
                    [
                        'business_id'   => $business->id,
                        'business_name' => $business->name,
                    ]
                ));
            } catch (\Throwable $e) {
                Log::warning('Notification de fiche non envoyée : ' . $e->getMessage());
            }
        }

        // Renvoie la fiche avec ses photos et le compteur à jour
        return response()->json(
            $business
                ->load(['photos' => fn ($q) => $q->whereNull('review_id')->orderByDesc('is_cover')->orderBy('id')])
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