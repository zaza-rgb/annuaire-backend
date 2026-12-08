<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Models\EventPhoto;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

// Galerie de l'événement (5 photos au maximum). L'affiche, elle, passe par le champ "photo"
// de POST /events et de PUT /organizer/events/{id} (events.photo_path).
class EventPhotoController extends Controller
{
    private const MAX_PHOTOS = 5;

    // Ajouter une photo à la galerie.
    // Brouillon ou en attente : aucun blocage. Événement approuvé, refusé, à compléter ou dépublié : comme pour
    // l'affiche, il repart en validation (statut "pending"), avec les mêmes exigences que la soumission.
    public function store(Request $request, $id)
    {
        $request->validate([
            'photo' => 'required|image|mimes:jpg,jpeg,png,webp|max:4096',
        ]);

        // Transaction + verrou sur l'événement : deux envois simultanés ne dépassent pas 5 photos.
        return DB::transaction(function () use ($request, $id) {
            $event = Event::lockForUpdate()->find($id);

            if (!$event) {
                return response()->json(['message' => 'Événement introuvable.'], 404);
            }

            if ($event->organizer_id !== $request->user()->id) {
                return response()->json(['message' => 'Cet événement ne vous appartient pas.'], 403);
            }

            if ($event->status === 'cancelled') {
                return response()->json(['message' => 'Un événement annulé ne peut pas être modifié.'], 409);
            }

            if ($event->ends_at?->isPast()) {
                return response()->json(['message' => 'Cet événement est terminé.'], 409);
            }

            if (EventPhoto::where('event_id', $event->id)->count() >= self::MAX_PHOTOS) {
                return response()->json([
                    'message' => 'La galerie est pleine : ' . self::MAX_PHOTOS . ' photos au maximum.',
                    'code'    => 'photo_limit',
                ], 409);
            }

            $resubmit = in_array($event->status, ['approved', 'rejected', 'complement_requested', 'unpublished'], true);

            if ($resubmit) {
                $missing = $request->user()->missingForSubmission();

                if ($missing !== []) {
                    return response()->json([
                        'message' => 'Avant de soumettre un événement, termine ces étapes.',
                        'code'    => 'verification_required',
                        'missing' => $missing,
                    ], 403);
                }
            }

            $photo = EventPhoto::create([
                'event_id'  => $event->id,
                'file_path' => $request->file('photo')->store('event-photos', 'public'),
            ]);

            if ($resubmit) {
                $event->status = 'pending';
                $event->moderation_reason = null;
                $event->save();
            }

            return response()->json([
                'id'           => $photo->id,
                'file_path'    => $photo->file_path,
                'event_status' => $event->status,
            ], 201);
        });
    }

    // Retirer une photo de la galerie. Pas de nouvelle validation : retirer une photo ne publie rien de nouveau.
    public function destroy(Request $request, $id, $photoId)
    {
        $event = Event::find($id);

        if (!$event) {
            return response()->json(['message' => 'Événement introuvable.'], 404);
        }

        if ($event->organizer_id !== $request->user()->id) {
            return response()->json(['message' => 'Cet événement ne vous appartient pas.'], 403);
        }

        if ($event->status === 'cancelled') {
            return response()->json(['message' => 'Un événement annulé ne peut pas être modifié.'], 409);
        }

        if ($event->ends_at?->isPast()) {
            return response()->json(['message' => 'Cet événement est terminé.'], 409);
        }

        $photo = EventPhoto::where('id', $photoId)->where('event_id', $event->id)->first();

        if (!$photo) {
            return response()->json(['message' => 'Photo introuvable.'], 404);
        }

        $path = $photo->file_path;
        $photo->delete();

        // Le fichier est supprimé seulement après la ligne en base
        Storage::disk('public')->delete($path);

        return response()->noContent();
    }
}
