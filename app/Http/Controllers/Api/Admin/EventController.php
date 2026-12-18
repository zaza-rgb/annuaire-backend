<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Models\EventDocument;
use App\Models\EventModerationLog;
use App\Models\EventOrder;
use App\Notifications\MerchantNotification;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

// Modération des événements. L'administrateur ne voit jamais les brouillons.
class EventController extends Controller
{
    // Statut actuel => décisions possibles. Tout le reste est refusé (409).
    private const TRANSITIONS = [
        'pending'     => ['approved', 'rejected', 'complement_requested'],
        'approved'    => ['unpublished'],
        'unpublished' => ['approved'],
    ];

    // GET /api/v1/admin/events?status=all|pending|approved|rejected|complement_requested|unpublished|cancelled
    public function index(Request $request)
    {
        $data = $request->validate([
            'status'   => 'sometimes|in:all,pending,approved,rejected,complement_requested,unpublished,cancelled',
            'per_page' => 'sometimes|integer|min:1|max:100',
        ]);

        $query = Event::with(['category', 'languages', 'organizer:id,name,email,role'])
            ->where('status', '!=', 'draft');

        if (isset($data['status']) && $data['status'] !== 'all') {
            $query->where('status', $data['status']);
        }

        return $query->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($data['per_page'] ?? 20);
    }

    // Fiche de revue : événement, organisateur (compte Organisateur ou Entreprise) et son profil, justificatifs, historique.
    public function show($id)
    {
        $event = Event::with(['category', 'languages', 'photos', 'documents', 'tickets', 'organizer.organizerProfile', 'organizer.merchantProfile'])
            ->where('status', '!=', 'draft')
            ->find($id);

        if (!$event) {
            return response()->json(['message' => 'Événement introuvable.'], 404);
        }

        $organizer = $event->organizer;
        $profile = $organizer->hostProfile();

        return response()->json([
            'event'     => $event->makeHidden(['organizer', 'documents', 'tickets']),
            'tickets'   => $event->tickets->map->present()->values(),
            'organizer' => [
                'id'             => $organizer->id,
                'role'           => $organizer->role,
                // « organizer » (compte Organisateur) ou « business » (compte Entreprise)
                'host_type'      => $organizer->role === 'organizer' ? 'organizer' : 'business',
                'name'           => $organizer->name,
                'email'          => $organizer->email,
                'email_verified' => $organizer->email_verified_at !== null,
                'profile'        => $profile
                    ? array_merge($profile->toArray(), ['logo_url' => $profile->logo_url ?? null])
                    : null,
            ],
            // Sans chemin de fichier : le téléchargement passe par la route dédiée
            'documents' => $event->documents->map(fn ($d) => $d->apiData())->values(),
            'history'   => EventModerationLog::with('admin:id,name')
                ->where('event_id', $event->id)
                ->orderBy('id')
                ->get(),
        ]);
    }

    // PATCH /api/v1/admin/events/{id}/status  { status, reason }
    // Le motif est obligatoire pour refuser, demander un complément ou dépublier.
    // refund_orders (facultatif, seulement avec unpublished) : les billets déjà payés passent à « to_refund »
    // (page « Ventes »), l'admin les rembourse ensuite avec le bouton « Rembourser ».
    public function updateStatus(Request $request, $id)
    {
        $data = $request->validate([
            'status' => 'required|in:approved,rejected,complement_requested,unpublished',
            'reason' => 'required_unless:status,approved|nullable|string|max:2000',
            'refund_orders' => 'sometimes|boolean',
        ]);

        // Verrou : deux administrateurs ne décident pas en même temps sur le même événement
        return DB::transaction(function () use ($request, $id, $data) {
            $event = Event::lockForUpdate()->find($id);

            if (!$event || $event->status === 'draft') {
                return response()->json(['message' => 'Événement introuvable.'], 404);
            }

            $from = $event->status;
            $to = $data['status'];

            if (!in_array($to, self::TRANSITIONS[$from] ?? [], true)) {
                return response()->json([
                    'message' => 'Cette décision n\'est pas possible pour le statut actuel de l\'événement.',
                    'code'    => 'invalid_transition',
                ], 409);
            }

            if ($to === 'approved' && $event->ends_at?->isPast()) {
                return response()->json([
                    'message' => 'Cet événement est terminé.',
                    'code'    => 'event_over',
                ], 409);
            }

            $reason = $to === 'approved' ? null : $data['reason'];

            $event->update(['status' => $to, 'moderation_reason' => $reason]);

            $toRefund = 0;
            if ($to === 'unpublished' && $request->boolean('refund_orders')) {
                $toRefund = EventOrder::where('event_id', $event->id)->where('status', 'paid')->update(['status' => 'to_refund']);

                // « Dépublier et rembourser » : l'événement n'aura pas lieu, on prévient les autres inscrits.
                // La dépublication simple ne prévient personne.
                DB::afterCommit(fn () => rescue(fn () => \App\Services\EventCancellationNotifier::notify($event, $reason)));
            }

            EventModerationLog::create([
                'event_id'    => $event->id,
                'admin_id'    => $request->user()->id,
                'action'      => $to,
                'from_status' => $from,
                'to_status'   => $to,
                'reason'      => $reason,
            ]);

            // Après l'enregistrement de la décision ; une panne d'e-mail ne l'annule pas
            DB::afterCommit(fn () => rescue(fn () => $event->organizer->notify(new MerchantNotification('event_' . $to, [
                'event_id' => $event->id,
                'title'    => $event->title,
                'reason'   => $reason,
            ]))));

            $event->load(['category', 'languages', 'organizer:id,name,email']);
            $event->setAttribute('orders_to_refund', $toRefund);

            return response()->json($event);
        });
    }

    // PATCH /api/v1/admin/events/{id}/documents/{documentId}/status  { status, reason }
    // Statut d'un justificatif : pending, verified ou rejected. Le motif est obligatoire pour rejeter.
    // Chaque décision est enregistrée dans l'historique de modération (document_verified, document_rejected, document_pending).
    public function updateDocumentStatus(Request $request, $id, $documentId)
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(EventDocument::STATUSES)],
            'reason' => 'required_if:status,rejected|nullable|string|max:2000',
        ]);

        return DB::transaction(function () use ($request, $id, $documentId, $data) {
            $event = Event::where('status', '!=', 'draft')->find($id);

            $document = $event
                ? EventDocument::lockForUpdate()->where('id', $documentId)->where('event_id', $event->id)->first()
                : null;

            if (!$document) {
                return response()->json(['message' => 'Justificatif introuvable.'], 404);
            }

            $reason = $data['status'] === 'rejected' ? $data['reason'] : null;
            $back = $data['status'] === 'pending';

            $document->update([
                'status'        => $data['status'],
                'status_reason' => $reason,
                // Retour à « pending » : la décision précédente est effacée (elle reste dans l'historique)
                'reviewed_by'   => $back ? null : $request->user()->id,
                'reviewed_at'   => $back ? null : now(),
            ]);

            EventModerationLog::create([
                'event_id'    => $event->id,
                'admin_id'    => $request->user()->id,
                'action'      => 'document_' . $data['status'],
                'document_id' => $document->id,
                'reason'      => $reason,
            ]);

            return response()->json($document->refresh()->apiData());
        });
    }

    // Télécharger un justificatif : chaque accès est enregistré.
    public function downloadDocument(Request $request, $id, $documentId)
    {
        $event = Event::where('status', '!=', 'draft')->find($id);

        $document = $event
            ? EventDocument::where('id', $documentId)->where('event_id', $event->id)->first()
            : null;

        if (!$document || !Storage::disk('local')->exists($document->file_path)) {
            return response()->json(['message' => 'Justificatif introuvable.'], 404);
        }

        EventModerationLog::create([
            'event_id'    => $event->id,
            'admin_id'    => $request->user()->id,
            'action'      => 'document_viewed',
            'document_id' => $document->id,
        ]);

        return Storage::disk('local')->download($document->file_path, $document->original_name);
    }
}
