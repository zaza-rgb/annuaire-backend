<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\Photo;
use App\Models\Review;
use Illuminate\Http\Request;

class PhotoController extends Controller
{
    // Nombre maximum de photos de la fiche (hors photos d'avis)
    private const MAX_BUSINESS_PHOTOS = 10;

    public function store(Request $request, $id)
    {
        $business = Business::find($id);
        if (!$business) {
            return response()->json(['message' => 'Commerce introuvable.'], 404);
        }

        $data = $request->validate([
            'photo'     => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:4096'],
            'review_id' => ['nullable', 'integer'],
        ]);

        $user     = $request->user();
        $reviewId = null;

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

            $count = Photo::where('business_id', $business->id)
                ->whereNull('review_id')
                ->count();

            if ($count >= self::MAX_BUSINESS_PHOTOS) {
                return response()->json([
                    'message' => 'Limite de ' . self::MAX_BUSINESS_PHOTOS . ' photos atteinte pour cette fiche.',
                ], 422);
            }
        }

        $path = $request->file('photo')->store('photos', 'public');

        $photo = Photo::create([
            'business_id' => $business->id,
            'review_id'   => $reviewId,
            'user_id'     => $user->id,
            'file_path'   => $path,
            'status'      => 'pending',
        ]);

        return response()->json($photo, 201);
    }
}