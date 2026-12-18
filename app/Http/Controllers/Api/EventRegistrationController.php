<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Models\EventInvitationRequest;
use App\Models\EventOrder;
use App\Models\EventRegistration;
use App\Services\TicketMailer;
use App\Support\MailTexts;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class EventRegistrationController extends Controller
{
    // Mes inscriptions actives, avec le code d'entrée.
    public function index(Request $request)
    {
        $registrations = EventRegistration::with('event')
            ->where('user_id', $request->user()->id)
            ->where('status', 'registered')
            ->get()
            ->sortBy(fn ($r) => $r->event->starts_at)
            ->values()
            ->map(fn ($r) => $this->present($r));

        return response()->json($registrations);
    }

    public function store(Request $request, $id)
    {
        // Compte facultatif : un visiteur s'inscrit avec son e-mail.
        $user = $request->user('sanctum');

        // Le compte administrateur sert uniquement à administrer.
        if ($user && $user->role === 'admin') {
            return response()->json([
                'message' => "Le compte administrateur ne peut pas s'inscrire à un événement.",
                'code'    => 'admin_account',
            ], 403);
        }

        // Formulaire de renseignements : nom et prénoms comme sur le passeport.
        if ($request->filled('phone')) {
            $request->merge(['phone' => preg_replace('/[\s\-().]/', '', $request->input('phone'))]);
        }

        $data = $request->validate([
            'last_name'         => 'required|string|max:80',
            'first_names'       => 'required|string|max:120',
            'nationality'       => 'required|alpha|size:2',
            'residence_country' => 'required|alpha|size:2',
            'residence_city'    => 'required|string|max:100',
            'email'             => 'required|email|max:255',
            'phone'             => ['required', 'regex:/^\+[1-9]\d{6,14}$/'],
            'accept_terms'      => 'accepted',
        ], [
            'phone.regex' => 'Entrez un numéro valide avec l’indicatif du pays.',
        ]);

        unset($data['accept_terms']);
        $data['nationality'] = strtoupper($data['nationality']);
        $data['residence_country'] = strtoupper($data['residence_country']);
        $data['full_name'] = $data['last_name'] . ' ' . $data['first_names'];
        $data['consent_at'] = now();
        // Langue de l'interface : les e-mails (billet, annulation) partent dans cette langue
        $data['locale'] = MailTexts::fromRequest($request);
        $data['email'] = Str::lower($data['email']);

        // Transaction + verrou sur l'événement : deux inscriptions simultanées
        // ne peuvent pas dépasser le nombre de places.
        $response = DB::transaction(function () use ($id, $user, $data) {
            $event = Event::where('id', $id)->where('status', 'approved')->lockForUpdate()->first();

            if (!$event) {
                return response()->json(['message' => 'Événement introuvable.'], 404);
            }

            // L'organisateur ne s'inscrit pas à son propre événement, connecté ou non.
            if (($user && (int) $user->id === (int) $event->organizer_id)
                || $data['email'] === Str::lower((string) $event->organizer?->email)) {
                return response()->json([
                    'message' => "L'organisateur ne peut pas s'inscrire à son propre événement.",
                    'code'    => 'own_event',
                ], 403);
            }

            if ($event->ends_at->isPast()) {
                return response()->json(['message' => 'Cet événement est terminé.'], 409);
            }

            // Entrée libre : pas d'inscription, donc ni code d'entrée ni pointage.
            if (!$event->registration_required) {
                return response()->json([
                    'message' => "Cet événement est en entrée libre : aucune inscription n'est nécessaire.",
                    'code'    => 'registration_not_required',
                ], 409);
            }

            if ($event->registration_deadline && $event->registration_deadline->isPast()) {
                return response()->json(['message' => 'Les inscriptions sont closes.'], 409);
            }

            $registration = $user
                ? EventRegistration::where('event_id', $event->id)->where('user_id', $user->id)->first()
                : null;
            // Une seule inscription par adresse e-mail et par événement.
            $registration ??= EventRegistration::where('event_id', $event->id)->where('email', $data['email'])->first();

            if ($registration && $registration->status === 'registered') {
                // Le billet est renvoyé à l'adresse inscrite, jamais affiché à celui qui la saisit.
                TicketMailer::send($registration->load('event'));

                return response()->json(['message' => 'Cette adresse est déjà inscrite. Le billet est renvoyé par e-mail.'], 409);
            }

            $taken = EventRegistration::where('event_id', $event->id)
                ->where('status', 'registered')
                ->count();

            // Places illimitées : capacity est vide (null), il n'y a pas de limite à vérifier.
            if ($event->capacity !== null && $taken >= $event->capacity) {
                return response()->json(['message' => 'Événement complet.'], 409);
            }

            if ($registration) {
                // Réinscription après annulation : on garde le même code d'entrée.
                // Sans le compte propriétaire, on change le code : l'ancien billet n'est pas révélé.
                if (!$user || (int) $registration->user_id !== (int) $user->id) {
                    $data['entry_code'] = EventRegistration::newEntryCode();
                }
                $registration->update(['status' => 'registered', 'checked_in_at' => null] + $data);
            } else {
                $registration = EventRegistration::create([
                    'event_id'   => $event->id,
                    'user_id'    => $user?->id,
                    'entry_code' => EventRegistration::newEntryCode(),
                    'status'     => 'registered',
                ] + $data);
            }

            return $registration->load('event');
        });

        if (!$response instanceof EventRegistration) {
            return $response;
        }

        // L'e-mail part après l'enregistrement : un échec d'envoi n'annule pas l'inscription.
        $sent = TicketMailer::send($response);

        return response()->json($this->present($response) + ['email_sent' => $sent], 201);
    }

    public function destroy(Request $request, $id)
    {
        $registration = EventRegistration::where('event_id', $id)
            ->where('user_id', $request->user()->id)
            ->where('status', 'registered')
            ->first();

        if (!$registration) {
            return response()->json(['message' => 'Inscription introuvable.'], 404);
        }

        if ($registration->checked_in_at) {
            return response()->json(['message' => 'Votre présence est déjà enregistrée.'], 409);
        }

        // Un billet payé ne s'annule pas en ligne : le remboursement passe par l'organisateur.
        if (EventOrder::where('registration_id', $registration->id)->where('status', 'paid')->exists()) {
            return response()->json([
                'message' => "Ce billet est payé : contactez l'organisateur pour l'annuler.",
                'code'    => 'paid_ticket',
            ], 409);
        }

        $registration->update(['status' => 'cancelled']);

        return response()->json(['message' => 'Inscription annulée.']);
    }

    private function present(EventRegistration $registration): array
    {
        $event = $registration->event;

        // Événement payant avec demande de lettre : le code n'est révélé qu'avec la lettre acceptée
        $letter = EventInvitationRequest::where('event_id', $registration->event_id)
            ->where('email', $registration->email)->value('status');
        $held = $letter === 'pending';

        return [
            'event_id'      => $registration->event_id,
            'entry_code'    => $held ? null : $registration->entry_code,
            'invitation_status' => $letter,
            'full_name'     => $registration->full_name,
            'status'        => $registration->status,
            'checked_in_at' => $registration->checked_in_at?->format('Y-m-d H:i:s'),
            'event'         => [
                'id'        => $event->id,
                'title'     => $event->title,
                'city'      => $event->city,
                'address'   => $event->address,
                'starts_at' => $event->starts_at->format('Y-m-d H:i:s'),
                'ends_at'   => $event->ends_at->format('Y-m-d H:i:s'),
                'status'    => $event->status,
            ],
        ];
    }
}
