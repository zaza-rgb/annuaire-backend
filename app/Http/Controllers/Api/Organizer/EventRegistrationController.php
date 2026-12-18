<?php

namespace App\Http\Controllers\Api\Organizer;

use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Models\EventRegistration;
use Illuminate\Http\Request;

class EventRegistrationController extends Controller
{
    // Liste des inscrits d'un de mes événements (nom seulement, pas d'e-mail ni de téléphone :
    // pour écrire à un inscrit, l'organisateur passera par la messagerie).
    public function index(Request $request, $id)
    {
        $event = $this->ownEvent($request, $id);

        if (!$event) {
            return response()->json(['message' => 'Événement introuvable.'], 404);
        }

        $registrations = EventRegistration::with('user:id,name')
            ->where('event_id', $event->id)
            ->where('status', 'registered')
            ->orderBy('id')
            ->get();

        return response()->json([
            'event_id'         => $event->id,
            'capacity'         => $event->capacity,
            'registered_count' => $registrations->count(),
            'checked_in_count' => $registrations->whereNotNull('checked_in_at')->count(),
            'registrations'    => $registrations->map(fn ($r) => [
                'id'            => $r->id,
                'user'          => ['id' => $r->user?->id, 'name' => $r->full_name ?? $r->user?->name],
                'entry_code'    => $r->entry_code,
                'checked_in_at' => $r->checked_in_at?->format('Y-m-d H:i:s'),
            ])->values(),
        ]);
    }

    // Enregistrer la présence à l'entrée avec le code (saisi ou lu depuis le QR).
    public function checkIn(Request $request, $id)
    {
        $event = $this->ownEvent($request, $id);

        if (!$event) {
            return response()->json(['message' => 'Événement introuvable.'], 404);
        }

        // Pas de pointage pour un événement annulé, refusé ou dépublié. Un événement repassé en attente
        // après une modification reste pointable, pour ne pas bloquer l'entrée le jour même.
        if (in_array($event->status, ['cancelled', 'rejected', 'unpublished'], true)) {
            return response()->json([
                'message' => "Le pointage n'est pas possible pour un événement annulé, refusé ou dépublié.",
                'code'    => 'check_in_not_allowed',
            ], 409);
        }

        // Pointage possible à partir du jour de l'événement (heure de São Paulo).
        if ($event->starts_at && now('America/Sao_Paulo')->toDateString() < $event->starts_at->toDateString()) {
            return response()->json([
                'message' => "Le pointage ouvre le jour de l'événement.",
                'code'    => 'check_in_not_open',
            ], 409);
        }

        $data = $request->validate([
            'entry_code' => 'required|string|max:20',
        ]);

        $code = strtoupper(trim($data['entry_code']));

        $registration = EventRegistration::with('user:id,name')
            ->where('event_id', $event->id)
            ->where('entry_code', $code)
            ->where('status', 'registered')
            ->first();

        if (!$registration) {
            return response()->json(['message' => 'Code invalide pour cet événement.'], 404);
        }

        if ($registration->checked_in_at) {
            return response()->json([
                'message'       => 'Présence déjà enregistrée.',
                'checked_in_at' => $registration->checked_in_at->format('Y-m-d H:i:s'),
            ], 409);
        }

        $registration->update(['checked_in_at' => now()]);

        return response()->json([
            'message'       => 'Présence enregistrée.',
            'user'          => ['id' => $registration->user?->id, 'name' => $registration->full_name ?? $registration->user?->name],
            'checked_in_at' => $registration->checked_in_at->format('Y-m-d H:i:s'),
        ]);
    }

    // Export CSV des inscrits d'un de mes événements : mêmes données que la liste (nom, code, présence),
    // sans e-mail ni téléphone. Séparateur « ; » et BOM UTF-8 pour que Excel ouvre les accents correctement.
    // Protection contre l'injection de formules : toute cellule qui commence par = + - @ (ou tabulation,
    // retour chariot) est précédée d'une apostrophe, pour qu'Excel ne l'exécute pas.
    public function export(Request $request, $id)
    {
        $event = $this->ownEvent($request, $id);

        if (!$event) {
            return response()->json(['message' => 'Événement introuvable.'], 404);
        }

        $data = $request->validate(['lang' => 'sometimes|in:fr,en,pt']);
        $lang = $data['lang'] ?? 'fr';

        $headers = [
            'fr' => ['Nom', 'Code d\'entrée', 'Présent', 'Heure du pointage', 'Date d\'inscription'],
            'en' => ['Name', 'Entry code', 'Present', 'Check-in time', 'Registration date'],
            'pt' => ['Nome', 'Código de entrada', 'Presente', 'Hora do check-in', 'Data da inscrição'],
        ][$lang];
        $yesNo = ['fr' => ['Oui', 'Non'], 'en' => ['Yes', 'No'], 'pt' => ['Sim', 'Não']][$lang];

        $registrations = EventRegistration::with('user:id,name')
            ->where('event_id', $event->id)
            ->where('status', 'registered')
            ->orderBy('id')
            ->get();

        return response()->streamDownload(function () use ($registrations, $headers, $yesNo) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, $headers, ';', '"', '\\');

            foreach ($registrations as $r) {
                fputcsv($out, array_map([$this, 'safeCell'], [
                    $r->full_name ?? $r->user?->name,
                    $r->entry_code,
                    $r->checked_in_at ? $yesNo[0] : $yesNo[1],
                    $r->checked_in_at?->format('Y-m-d H:i:s'),
                    $r->created_at?->format('Y-m-d H:i:s'),
                ]), ';', '"', '\\');
            }

            fclose($out);
        }, "inscrits-evenement-{$event->id}.csv", ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    // Neutralise une cellule qu'un tableur lirait comme une formule
    private function safeCell($value): string
    {
        $text = (string) ($value ?? '');

        return preg_match('/^[=+\-@\t\r]/', $text) ? "'" . $text : $text;
    }

    private function ownEvent(Request $request, $id): ?Event
    {
        return Event::where('id', $id)
            ->where('organizer_id', $request->user()->id)
            ->first();
    }
}
