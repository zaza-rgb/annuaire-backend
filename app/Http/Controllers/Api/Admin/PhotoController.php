<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Photo;
use Illuminate\Http\Request;

class PhotoController extends Controller
{
    /**
     * Onglet « Photos » de l'admin.
     *
     * kind=business (défaut) : photos que le commerçant ajoute à sa fiche (review_id nul).
     *   En attente : on ne liste que les photos des fiches DÉJÀ validées.
     *   (La photo envoyée à l'inscription se valide avec la fiche, dans l'onglet « Fiches ».)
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

        $photo->status = $data['status'];
        $photo->save();

        return $photo->load(['business:id,name,city,status', 'user:id,name,email']);
    }
}
