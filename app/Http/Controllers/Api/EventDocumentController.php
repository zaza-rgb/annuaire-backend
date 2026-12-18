<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Models\EventDocument;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

// Justificatifs d'un événement : réservés au compte propriétaire (Organisateur ou Entreprise).
// Les fichiers sont sur le disque privé « local » (pas de lien public, php artisan storage:link ne les expose pas).
// Chaque justificatif a un type (affiche, lieu, identité…) et un statut donné par l'administrateur
// (pending, verified, rejected) ; un nouvel envoi est toujours « pending ».
class EventDocumentController extends Controller
{
    // 10 au maximum : un justificatif par type annoncé, avec de la marge pour les pièces en plusieurs fichiers
    private const MAX_DOCUMENTS = 10;

    // Statuts où un justificatif peut être supprimé : l'organisateur est en train de préparer
    // ou de corriger son dossier. Pendant la revue (pending), une fois approuvé ou dépublié,
    // les justificatifs restent : ce sont les preuves de l'administrateur.
    private const DELETABLE_STATUSES = ['draft', 'rejected', 'complement_requested'];

    // Liste de mes justificatifs pour cet événement (sans chemin de fichier).
    public function index(Request $request, $id)
    {
        $event = $this->ownedEvent($request, $id);

        if ($event instanceof JsonResponse) {
            return $event;
        }

        return response()->json(
            EventDocument::where('event_id', $event->id)->orderBy('id')->get()->map(fn ($d) => $d->apiData())->values()
        );
    }

    // Envoyer un justificatif (PDF, JPG ou PNG, 5 Mo au maximum, 10 par événement).
    // Champ type facultatif pour l'instant (« other » par défaut) : le front actuel ne l'envoie pas encore.
    // Aucun blocage e-mail / sécurité / profil et aucun changement de statut : un justificatif
    // n'est pas publié, il sert à la revue de l'administrateur.
    public function store(Request $request, $id)
    {
        $data = $request->validate([
            'document' => 'required|file|mimes:pdf,jpg,jpeg,png|max:5120',
            'type'     => ['sometimes', 'nullable', Rule::in(EventDocument::TYPES)],
        ]);

        // Transaction + verrou sur l'événement : deux envois simultanés ne dépassent pas 5 justificatifs.
        return DB::transaction(function () use ($request, $id, $data) {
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

            if (EventDocument::where('event_id', $event->id)->count() >= self::MAX_DOCUMENTS) {
                return response()->json([
                    'message' => 'Il y a déjà ' . self::MAX_DOCUMENTS . ' justificatifs : supprime-en un avant d\'en ajouter.',
                    'code'    => 'document_limit',
                ], 409);
            }

            $file = $request->file('document');

            $document = EventDocument::create([
                'event_id'      => $event->id,
                'type'          => $data['type'] ?? 'other',
                'status'        => 'pending',
                'original_name' => $this->cleanName($file->getClientOriginalName()),
                // Nom aléatoire sur le disque privé ; le nom d'origine reste en base pour le téléchargement
                'file_path'     => $file->store('event-documents', 'local'),
                // Type lu par le serveur, pas celui annoncé par le navigateur
                'mime_type'     => $file->getMimeType() ?: 'application/octet-stream',
                'size'          => $file->getSize(),
            ]);

            return response()->json($document->refresh()->apiData(), 201);
        });
    }

    // Télécharger un de mes justificatifs (le jeton est envoyé dans l'en-tête : le front passe par un blob).
    public function download(Request $request, $id, $documentId)
    {
        $event = $this->ownedEvent($request, $id);

        if ($event instanceof JsonResponse) {
            return $event;
        }

        $document = EventDocument::where('id', $documentId)->where('event_id', $event->id)->first();

        if (!$document || !Storage::disk('local')->exists($document->file_path)) {
            return response()->json(['message' => 'Justificatif introuvable.'], 404);
        }

        return Storage::disk('local')->download($document->file_path, $document->original_name);
    }

    // Supprimer un justificatif : seulement pour un brouillon, un événement refusé ou à compléter.
    // En revue, approuvé ou dépublié : 409 document_locked (l'organisateur ajoute un nouveau
    // justificatif s'il doit en remplacer un, dans la limite de 5).
    public function destroy(Request $request, $id, $documentId)
    {
        $event = $this->ownedEvent($request, $id);

        if ($event instanceof JsonResponse) {
            return $event;
        }

        if ($event->status === 'cancelled') {
            return response()->json(['message' => 'Un événement annulé ne peut pas être modifié.'], 409);
        }

        if ($event->ends_at?->isPast()) {
            return response()->json(['message' => 'Cet événement est terminé.'], 409);
        }

        if (!in_array($event->status, self::DELETABLE_STATUSES, true)) {
            return response()->json([
                'message' => 'Les justificatifs ne peuvent plus être supprimés : ils font partie du dossier examiné par l\'administrateur. Tu peux en ajouter un nouveau.',
                'code'    => 'document_locked',
            ], 409);
        }

        $document = EventDocument::where('id', $documentId)->where('event_id', $event->id)->first();

        if (!$document) {
            return response()->json(['message' => 'Justificatif introuvable.'], 404);
        }

        $path = $document->file_path;
        $document->delete();

        // Le fichier est supprimé seulement après la ligne en base
        Storage::disk('local')->delete($path);

        return response()->noContent();
    }

    // L'événement, ou la réponse d'erreur (404 introuvable, 403 pas le propriétaire).
    private function ownedEvent(Request $request, $id): Event|JsonResponse
    {
        $event = Event::find($id);

        if (!$event) {
            return response()->json(['message' => 'Événement introuvable.'], 404);
        }

        if ($event->organizer_id !== $request->user()->id) {
            return response()->json(['message' => 'Cet événement ne vous appartient pas.'], 403);
        }

        return $event;
    }

    // Nom d'origine : sans caractères de contrôle ni séparateurs de dossier, 255 caractères au maximum.
    private function cleanName(string $name): string
    {
        $clean = preg_replace('/[\x00-\x1F\x7F\/\\\\]/u', '', $name) ?? '';
        $clean = trim(mb_substr($clean, 0, 255));

        return $clean !== '' ? $clean : 'document';
    }
}
