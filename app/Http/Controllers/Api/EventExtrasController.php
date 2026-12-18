<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Event;

// Page détail : photos de la galerie, événements similaires, événements passés de l'organisateur
class EventExtrasController extends Controller
{
    public function show($id)
    {
        $event = Event::where('status', 'approved')->findOrFail($id);
        $others = fn () => Event::where('status', 'approved')->where('id', '!=', $event->id);
        $card = fn ($e) => [
            'id' => $e->id, 'title' => $e->title, 'city' => $e->city,
            'starts_at' => $e->starts_at?->format('Y-m-d H:i:s'), 'photo_path' => $e->photo_path,
        ];

        // Même catégorie et à venir
        $similar = $others()->where('event_category_id', $event->event_category_id)
            ->where('ends_at', '>=', now())->orderBy('starts_at')->limit(4)->get();
        $past = $others()->where('organizer_id', $event->organizer_id)
            ->where('ends_at', '<', now())->orderByDesc('starts_at')->limit(4)->get();

        return response()->json([
            'photos'  => collect($event->photos)->pluck('file_path')->values(),
            'similar' => $similar->map($card),
            'past'    => $past->map($card),
        ]);
    }
}
