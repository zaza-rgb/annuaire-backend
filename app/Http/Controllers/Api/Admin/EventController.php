<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Models\EventDocument;
use App\Models\EventModerationLog;
use App\Notifications\MerchantNotification;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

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

        $query = Event::with(['category', 'languages', 'organizer:id,name,email'])
            ->where('status', '!=', 'draft');

        if (isset($data['status']) && $data['status'] !== 'all') {
            $query->where('status', $data['status']);
        }

        return $query->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($data['per_page'] ?? 20);
    }

    // Fiche de revue : événement, organisateur et son profil, justificatifs, historique.
    public function show($id)
    {
        $event = Event::with(['category', 'languages', 'photos', 'documents', 'organizer.organizerProfile'])
            ->where('status', '!=', 'draft')
            ->find($id);

        if (!$event) {
            return response()->json(['message' => 'Événement introuvable.'], 404);
        }

        $organizer = $event->organizer;
        $profile = $organizer->organizerProfile;

        return response()->json([
            'event'     => $event->makeHidden(['organizer', 'documents']),
            'organizer' => [
                'id'             => $organizer->id,
                'name'           => $organizer->name,
                'email'          => $organizer->email,
                'email_verified' => $organizer->email_verified_at !== null,
                'profile'        => $profile
                    ? array_merge($profile->toArray(), ['logo_url' => $profile->logo_url])
                    : null,
            ],
            // Sans chemin de fichier : le téléchargement passe par la route dédiée
            'documents' => $event->documents->map(fn ($d) => [
                'id'            => $d->id,
                'original_name' => $d->original_name,
                'mime_type'     => $d->mime_type,
                'size'          => $d->size,
                'created_at'    => $d->created_at?->format('Y-m-d H:i:s'),
            ])->values(),
            'history'   => EventModerationLog::with('admin:id,name')
                ->where('event_id', $event->id)
                ->orderBy('id')
                ->get(),
        ]);
    }

    // PATCH /api/v1/admin/events/{id}/status  { status, reason }
    // Le motif est obligatoire pour refuser, demander un complément ou dépublier.
    public function updateStatus(Request $request, $id)
    {
        $data = $request->validate([
            'status' => 'required|in:approved,rejected,complement_requested,unpublished',
            'reason' => 'required_unless:status,approved|nullable|string|max:2000',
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

            return response()->json($event->load(['category', 'languages', 'organizer:id,name,email']));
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
