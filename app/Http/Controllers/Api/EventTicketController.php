<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Models\EventTicketType;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

// Billets d'un événement payant, gérés par le compte propriétaire (Organisateur ou Entreprise).
class EventTicketController extends Controller
{
    private const MAX_TICKETS = 10;

    public function index(Request $request, $id)
    {
        $event = $this->ownEvent($request, $id, $error);
        if ($error) {
            return $error;
        }

        return response()->json($event->tickets->map->present()->values());
    }

    public function store(Request $request, $id)
    {
        $event = $this->ownEvent($request, $id, $error, true);
        if ($error) {
            return $error;
        }

        if ($event->tickets()->count() >= self::MAX_TICKETS) {
            return response()->json([
                'message' => 'Dix types de billets au maximum.',
                'code'    => 'ticket_limit',
            ], 409);
        }

        $data = $this->validated($request, $event, false);
        $ticket = $event->tickets()->create($data);

        return response()->json($ticket->present(), 201);
    }

    public function update(Request $request, $id, $ticketId)
    {
        $event = $this->ownEvent($request, $id, $error, true);
        if ($error) {
            return $error;
        }

        $ticket = $event->tickets()->find($ticketId);
        if (!$ticket) {
            return response()->json(['message' => 'Billet introuvable.'], 404);
        }

        $data = $this->validated($request, $event, true, $ticket);
        if ($data === []) {
            return response()->json(['message' => 'Aucun champ à modifier.'], 422);
        }
        $ticket->fill($data)->save();

        return response()->json($ticket->present());
    }

    public function destroy(Request $request, $id, $ticketId)
    {
        $event = $this->ownEvent($request, $id, $error, true);
        if ($error) {
            return $error;
        }

        $ticket = $event->tickets()->find($ticketId);
        if (!$ticket) {
            return response()->json(['message' => 'Billet introuvable.'], 404);
        }

        // Un événement payant publié garde au moins un billet
        if (in_array($event->status, ['pending', 'approved'], true) && $event->tickets()->count() <= 1) {
            return response()->json([
                'message' => "Un événement payant doit garder au moins un billet.",
                'code'    => 'last_ticket',
            ], 409);
        }

        $ticket->delete();

        return response()->noContent();
    }

    // Événement du compte connecté ; $write : l'événement doit être payant, ni annulé ni terminé.
    private function ownEvent(Request $request, $id, &$error, bool $write = false): ?Event
    {
        $error = null;
        $event = Event::find($id);

        if (!$event) {
            $error = response()->json(['message' => 'Événement introuvable.'], 404);
            return null;
        }
        if ($event->organizer_id !== $request->user()->id) {
            $error = response()->json(['message' => 'Cet événement ne vous appartient pas.'], 403);
            return null;
        }
        if ($write) {
            if ($event->status === 'cancelled') {
                $error = response()->json(['message' => 'Un événement annulé ne peut pas être modifié.'], 409);
                return null;
            }
            if ($event->ends_at?->isPast()) {
                $error = response()->json(['message' => 'Cet événement est terminé.'], 409);
                return null;
            }
            if ($event->is_free) {
                $error = response()->json([
                    'message' => "Cet événement est gratuit : passez-le en payant pour ajouter des billets.",
                    'code'    => 'event_is_free',
                ], 409);
                return null;
            }
        }

        return $event;
    }

    private function validated(Request $request, Event $event, bool $partial, ?EventTicketType $ticket = null): array
    {
        $s = $partial ? 'sometimes|' : '';
        $v = $request->validate([
            'name'        => $s . 'required|string|max:100',
            'description' => $s . 'nullable|string|max:500',
            'price'       => $s . 'required|' . ($event->currency === 'XOF' ? 'integer|min:100' : 'numeric|min:1') . '|max:1000000',
            'quantity'    => $s . 'nullable|integer|min:1|max:100000',
            'sales_start' => $s . 'nullable|date',
            'sales_end'   => $s . 'nullable|date',
        ]);

        $data = collect($v)->except('price')->all();
        if (array_key_exists('price', $v)) {
            $data['price_cents'] = (int) round($v['price'] * 100);
        }

        // La vente se termine au plus tard à la fin de l'événement, et finit après son début.
        $start = array_key_exists('sales_start', $data) ? $data['sales_start'] : $ticket?->sales_start;
        $end = array_key_exists('sales_end', $data) ? $data['sales_end'] : $ticket?->sales_end;
        if ($start && $end && Carbon::parse($end)->lte(Carbon::parse($start))) {
            throw ValidationException::withMessages(['sales_end' => ['La fin de la vente doit être après son début.']]);
        }
        if ($end && $event->ends_at && Carbon::parse($end)->gt($event->ends_at)) {
            throw ValidationException::withMessages(['sales_end' => ["La vente doit se terminer avant la fin de l'événement."]]);
        }

        return $data;
    }
}
