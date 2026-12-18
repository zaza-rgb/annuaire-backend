<?php

namespace App\Http\Controllers\Api\Organizer;

use App\Http\Controllers\Controller;
use App\Models\Event;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

// Dupliquer un de mes événements en nouveau brouillon (pour répéter un événement).
// Copié : contenu, catégorie, langues, format, lieu ou lien en ligne, places, inscription, contacts.
// Pas copié : dates, affiche, galerie, justificatifs, statut et motifs de modération.
class EventDuplicateController extends Controller
{
    // POST /api/v1/organizer/events/{id}/duplicate  { title? }
    public function store(Request $request, $id)
    {
        $data = $request->validate([
            'title' => 'sometimes|nullable|string|max:150',
        ]);

        $source = Event::with('languages:id')->find($id);

        if (!$source) {
            return response()->json(['message' => 'Événement introuvable.'], 404);
        }

        if ($source->organizer_id !== $request->user()->id) {
            return response()->json(['message' => 'Cet événement ne vous appartient pas.'], 403);
        }

        // Titre proposé par le front (traduit) ; sinon « titre (copie) », sans dépasser 150 caractères
        $title = filled($data['title'] ?? null)
            ? $data['title']
            : ($source->title ? Str::limit($source->title, 140, '') . ' (copie)' : null);

        $copy = DB::transaction(function () use ($source, $request, $title) {
            $copy = Event::create([
                'title'                 => $title,
                'description'           => $source->description,
                'event_category_id'     => $source->event_category_id,
                'city'                  => $source->city,
                'address'               => $source->address,
                'latitude'              => $source->latitude,
                'longitude'             => $source->longitude,
                'format'                => $source->format,
                'online_url'            => $source->online_url,
                'country_code'          => 'BR',
                'capacity'              => $source->capacity,
                'unlimited_capacity'    => $source->unlimited_capacity,
                'registration_required' => $source->registration_required,
                'contact_email'         => $source->contact_email,
                'contact_phone'         => $source->contact_phone,
                'contact_whatsapp'      => $source->contact_whatsapp,
                'starts_at'             => null,
                'ends_at'               => null,
                'organizer_id'          => $request->user()->id,
                'status'                => 'draft',
            ]);

            $copy->languages()->sync($source->languages->pluck('id')->all());

            return $copy;
        });

        return response()->json($copy->refresh()->load(['category', 'languages']), 201);
    }
}
