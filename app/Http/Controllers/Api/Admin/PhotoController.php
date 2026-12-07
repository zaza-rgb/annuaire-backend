<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Photo;
use App\Notifications\MerchantNotification;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class PhotoController extends Controller
{
    /**
     * Onglet « Photos » de l'admin.
     *
     * kind=business (défaut) : photos que le commerçant ajoute à sa fiche (review_id nul) :
     *   photos de galerie et nouvelles photos principales.
     *   En attente : on ne liste que les photos des fiches DÉJÀ validées.
     *   (Les photos envoyées avant la validation de la fiche, dont la photo d'inscription,
     *   se valident avec la fiche, dans l'onglet « Fiches ».)
     * kind=review : photos jointes aux avis des visiteurs (review_id non nul).
     */
    public function index(Request $request)
    {
        $data = $request->validate([
            'status'   => ['nullable', 'in:pending,approved,rejected'],
            'kind'     => ['nullable', 'in:business,review'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $status  = $data['status'] ?? 'pending';
        $kind    = $data['kind'] ?? 'business';
        $perPage = $data['per_page'] ?? 20;

        $query = Photo::with(['business:id,name,city,status', 'user:id,name,email'])
            ->where('status', $status);

        if ($kind === 'review') {
            $query->whereNotNull('review_id');
        } else {
            $query->whereNull('review_id');

            if ($status === 'pending') {
                $query->whereHas('business', fn ($q) => $q->where('status', 'approved'));
            }
        }

        return $query
            ->orderBy('created_at')
            ->orderBy('id')
            ->paginate($perPage);
    }

    public function updateStatus(Request $request, $id)
    {
        $data = $request->validate([
            'status' => ['required', 'in:approved,rejected'],
        ]);

        $photo = Photo::find($id);
        if (!$photo) {
            return response()->json(['message' => 'Photo introuvable.'], 404);
        }

        $previousStatus = $photo->status;

        DB::transaction(function () use ($photo, $data) {
            $photo->status = $data['status'];
            $photo->save();

            // Une nouvelle photo principale validée remplace l'ancienne (supprimée).
            // Refusée : l'ancienne reste affichée.
            if ($data['status'] === 'approved' && $photo->is_cover && $photo->review_id === null) {
                $photo->replaceOtherCovers();
            }
        });

        // Notification au propriétaire de la fiche : photos de fiche seulement
        // (pas les photos d'avis), si le statut change vraiment et s'il y a un propriétaire.
        if ($photo->review_id === null && $previousStatus !== $data['status']) {
            try {
                $business = $photo->business()->first();

                if ($business && $business->owner_id !== null) {
                    $business->owner?->notify(new MerchantNotification(
                        $data['status'] === 'approved' ? 'photo_approved' : 'photo_rejected',
                        [
                            'business_id'   => $business->id,
                            'business_name' => $business->name,
                            'photo_id'      => $photo->id,
                        ]
                    ));
                }
            } catch (\Throwable $e) {
                Log::warning('Notification de photo non envoyée : ' . $e->getMessage());
            }
        }

        return $photo->load(['business:id,name,city,status', 'user:id,name,email']);
    }
}