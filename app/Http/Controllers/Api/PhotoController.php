<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\Photo;
use App\Models\Review;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class PhotoController extends Controller
{
    // Nombre maximum de photos de galerie par fiche (la photo principale et les photos d'avis ne comptent pas)
    private const MAX_GALLERY_PHOTOS = 10;

    public function store(Request $request, $id)
    {
        $business = Business::find($id);
        if (!$business) {
            return response()->json(['message' => 'Commerce introuvable.'], 404);
        }

        $data = $request->validate([
            'photo'     => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:4096'],
            'review_id' => ['nullable', 'integer'],
            // cover = photo principale (une seule), gallery = photo de galerie.
            // Sans type : la première photo d'une fiche devient la principale, les suivantes vont en galerie.
            'type'      => ['nullable', 'in:cover,gallery'],
        ]);

        $user     = $request->user();
        $reviewId = null;
        $isCover  = false;

        if (!empty($data['review_id'])) {
            // Photo jointe à un avis : la fiche doit être publique
            if ($business->status !== 'approved') {
                return response()->json(['message' => 'Commerce introuvable.'], 404);
            }

            $review = Review::where('id', $data['review_id'])
                ->where('business_id', $business->id)
                ->where('user_id', $user->id)
                ->first();

            if (!$review) {
                return response()->json([
                    'message' => 'Cet avis n\'existe pas ou n\'est pas le vôtre.',
                    'errors'  => ['review_id' => ['Avis invalide pour ce commerce.']],
                ], 422);
            }
            $reviewId = $review->id;
        } else {
            // Photo de la fiche : réservée au propriétaire
            if ($business->owner_id !== $user->id) {
                return response()->json([
                    'message' => 'Vous ne pouvez ajouter des photos qu\'à vos propres fiches.',
                ], 403);
            }

            if ($business->status === 'rejected') {
                return response()->json([
                    'message' => 'Cette fiche a été refusée : vous ne pouvez plus y ajouter de photo.',
                ], 422);
            }

            $hasCover = Photo::where('business_id', $business->id)
                ->whereNull('review_id')
                ->where('is_cover', true)
                ->exists();

            $type    = $data['type'] ?? ($hasCover ? 'gallery' : 'cover');
            $isCover = $type === 'cover';

            if (!$isCover) {
                $count = Photo::where('business_id', $business->id)
                    ->whereNull('review_id')
                    ->where('is_cover', false)
                    ->count();

                if ($count >= self::MAX_GALLERY_PHOTOS) {
                    return response()->json([
                        'message' => 'Limite de ' . self::MAX_GALLERY_PHOTOS . ' photos de galerie atteinte pour cette fiche.',
                    ], 422);
                }
            }
        }

        $path = $request->file('photo')->store('photos', 'public');

        if ($isCover) {
            // Une seule photo principale en attente à la fois : la nouvelle remplace une photo
            // principale en attente ou refusée. La photo principale VALIDÉE reste affichée
            // jusqu'à ce que l'admin valide la nouvelle.
            Photo::where('business_id', $business->id)
                ->whereNull('review_id')
                ->where('is_cover', true)
                ->where('status', '!=', 'approved')
                ->get()
                ->each(function (Photo $old) {
                    Storage::disk('public')->delete($old->file_path);
                    $old->delete();
                });
        }

        $photo = Photo::create([
            'business_id' => $business->id,
            'review_id'   => $reviewId,
            'user_id'     => $user->id,
            'is_cover'    => $isCover,
            'file_path'   => $path,
            'status'      => 'pending',
        ]);

        return response()->json($photo, 201);
    }

    // Supprime une photo de galerie encore « en attente » (réservé au propriétaire de la fiche)
    public function destroy(Request $request, $id, $photoId)
    {
        $business = Business::find($id);
        if (!$business) {
            return response()->json(['message' => 'Commerce introuvable.'], 404);
        }

        if ($business->owner_id !== $request->user()->id) {
            return response()->json([
                'message' => 'Vous ne pouvez supprimer que les photos de vos propres fiches.',
            ], 403);
        }

        // Photo de la fiche (pas une photo d'avis)
        $photo = Photo::where('id', $photoId)
            ->where('business_id', $business->id)
            ->whereNull('review_id')
            ->first();

        if (!$photo) {
            return response()->json(['message' => 'Photo introuvable.'], 404);
        }

        if ($photo->is_cover) {
            return response()->json([
                'message' => 'La photo principale se change depuis « Mon établissement ».',
            ], 422);
        }

        if ($photo->status !== 'pending') {
            return response()->json([
                'message' => 'Seule une photo en attente peut être supprimée.',
            ], 422);
        }

        Storage::disk('public')->delete($photo->file_path);
        $photo->delete();

        return response()->json(['message' => 'Photo supprimée.']);
    }
}
