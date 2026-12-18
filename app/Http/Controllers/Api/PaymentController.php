<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Models\EventInvitationRequest;
use App\Models\EventOrder;
use App\Models\EventRegistration;
use App\Services\InvitationNotifier;
use App\Services\OrderRefunder;
use App\Services\PayementGateway;
use App\Services\ReceiptPdf;
use App\Services\StripeCheckout;
use App\Services\TicketMailer;
use App\Support\MailTexts;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

// Lot G : achat d'un billet par carte (Stripe Checkout), avec ou sans compte.
class PaymentController extends Controller
{
    // POST /events/{id}/checkout : enregistre la commande et renvoie la clé du formulaire Stripe intégré.
    public function checkout(Request $request, $id)
    {
        // L'acheteur choisit : carte, Pix ou Mobile Money
        $methods = self::methodsFor((string) Event::where('id', $id)->value('currency'));
        $method = (string) $request->input('payment_method', $methods[0] ?? '');
        if (!in_array($method, $methods, true)) {
            return response()->json(['message' => "Ce moyen de paiement n'est pas disponible."], 503);
        }
        $mobile = $method === 'mobile';

        $user = $request->user('sanctum');
        if ($user && $user->role === 'admin') {
            return response()->json([
                'message' => "Le compte administrateur ne peut pas acheter de billet.",
                'code'    => 'admin_account',
            ], 403);
        }

        if ($request->filled('phone')) {
            $request->merge(['phone' => preg_replace('/[\s\-().]/', '', $request->input('phone'))]);
        }

        $data = $request->validate([
            'ticket_type_id'    => 'required|integer',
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

        // Lot K : demande de lettre d'invitation avec le billet (passeport en multipart)
        $wantsLetter = $request->boolean('invitation');
        $inv = [];
        if ($wantsLetter) {
            $inv = $request->validate([
                'passport_number'     => ['required', 'regex:/^(?=.*[A-Za-z0-9])[A-Za-z0-9\- ]{5,20}$/'],
                'passport_issued_on'  => 'required|date|before_or_equal:today',
                'passport_expires_on' => 'required|date|after:today',
                'passport_file'       => 'required|file|mimes:pdf,jpg,jpeg,png|max:5120',
            ], [
                'required'                           => 'Veuillez remplir tous les champs du passeport.',
                'passport_number.regex'              => 'Numéro de passeport : 5 à 20 lettres, chiffres, tirets ou espaces.',
                'passport_issued_on.before_or_equal' => 'La date de délivrance ne peut pas être dans le futur.',
                'passport_expires_on.after'          => 'Ce passeport est expiré.',
                'passport_file.mimes'                => 'La copie doit être un PDF, un JPG ou un PNG.',
                'passport_file.max'                  => 'La copie dépasse 5 Mo.',
                'passport_file.uploaded'             => "La copie n'a pas pu être envoyée (fichier trop lourd ?).",
            ]);
        }

        $ticketId = (int) $data['ticket_type_id'];
        unset($data['accept_terms'], $data['ticket_type_id']);
        $data['nationality'] = strtoupper($data['nationality']);
        $data['residence_country'] = strtoupper($data['residence_country']);
        $data['full_name'] = $data['last_name'] . ' ' . $data['first_names'];
        $data['consent_at'] = now()->toDateTimeString();
        // Langue de l'interface : billet, reçu et remboursement partent dans cette langue
        $data['locale'] = MailTexts::fromRequest($request);
        $data['email'] = Str::lower($data['email']);

        $abandoned = [];

        // Un paiement Mobile Money déjà envoyé ne doit pas être payé une deuxième fois.
        if (PayementGateway::configured()) {
            $sent = EventOrder::where('event_id', $id)->where('email', $data['email'])
                ->whereIn('status', ['pending', 'expired'])->where('stripe_session_id', 'like', 'PAY-%')
                ->latest('id')->first();
            try {
                if ($sent && in_array(PayementGateway::status($sent->stripe_session_id)['status'] ?? null, ['under_review', 'paid'], true)) {
                    return response()->json([
                        'session_id' => PayementGateway::token($sent->id),
                        'sent'       => true,
                    ]);
                }
            } catch (\Throwable $e) {
                report($e);

                return response()->json(['message' => "Le service de paiement ne répond pas. Réessayez."], 502);
            }
        }

        $result = DB::transaction(function () use ($id, $ticketId, $user, $data, $wantsLetter, $inv, &$abandoned) {
            $event = Event::where('id', $id)->where('status', 'approved')->lockForUpdate()->first();

            if (!$event) {
                return response()->json(['message' => 'Événement introuvable.'], 404);
            }
            if (($user && (int) $user->id === (int) $event->organizer_id)
                || $data['email'] === Str::lower((string) $event->organizer?->email)) {
                return response()->json([
                    'message' => "L'organisateur ne peut pas acheter un billet de son propre événement.",
                    'code'    => 'own_event',
                ], 403);
            }
            if ($event->is_free) {
                return response()->json(['message' => "Cet événement est gratuit : inscrivez-vous directement.", 'code' => 'event_is_free'], 409);
            }
            if ($event->ends_at->isPast()) {
                return response()->json(['message' => 'Cet événement est terminé.'], 409);
            }
            if ($event->registration_deadline && $event->registration_deadline->isPast()) {
                return response()->json(['message' => 'Les inscriptions sont closes.'], 409);
            }

            $registered = EventRegistration::where('event_id', $event->id)
                ->where('status', 'registered')
                ->where(function ($q) use ($user, $data) {
                    $q->where('email', $data['email']);
                    if ($user) {
                        $q->orWhere('user_id', $user->id);
                    }
                })
                ->first();

            if ($registered) {
                if (EventInvitationRequest::where('event_id', $event->id)->where('email', $data['email'])->where('status', 'pending')->exists()) {
                    return response()->json([
                        'message' => "Votre demande de lettre d'invitation est en cours d'examen. Vous recevrez votre lettre et votre billet par e-mail.",
                        'code'    => 'invitation_pending',
                    ], 409);
                }
                TicketMailer::send($registered->load('event'));

                return response()->json(['message' => 'Cette adresse a déjà un billet. Il est renvoyé par e-mail.'], 409);
            }

            if ($wantsLetter) {
                if ($inv['passport_expires_on'] <= $event->ends_at->toDateString()) {
                    return response()->json(['message' => "Le passeport doit rester valable après la fin de l'événement."], 422);
                }
                $existing = EventInvitationRequest::where('event_id', $event->id)->where('email', $data['email'])->first();
                if ($existing && !in_array($existing->status, ['refused', 'awaiting_payment'], true)) {
                    return response()->json(['message' => "Une demande de lettre existe déjà pour cette adresse."], 409);
                }
            }

            $ticket = $event->tickets()->find($ticketId);
            if (!$ticket) {
                return response()->json(['message' => 'Billet introuvable.'], 404);
            }
            if (!$ticket->onSale()) {
                return response()->json(['message' => "La vente de ce billet est fermée.", 'code' => 'not_on_sale'], 409);
            }

            if ($event->currency === 'XOF' && ($ticket->price_cents < 10000 || $ticket->price_cents % 100 !== 0)) {
                return response()->json(['message' => 'Le prix de ce billet doit être un nombre entier d’au moins 100 FCFA.'], 409);
            }

            // Un nouvel essai avec la même adresse remplace la commande précédente.
            $previous = EventOrder::where('event_id', $event->id)->where('email', $data['email'])->where('status', 'pending')->get();
            foreach ($previous as $old) {
                $old->update(['status' => 'expired']);
                if ($old->stripe_session_id && !PayementGateway::handles($old)) {
                    $abandoned[] = $old->stripe_session_id;
                }
            }

            if ($event->capacity !== null) {
                $taken = EventRegistration::where('event_id', $event->id)->where('status', 'registered')->count()
                    + EventOrder::where('event_id', $event->id)->holding()->count();
                if ($taken >= $event->capacity) {
                    return response()->json(['message' => 'Événement complet.'], 409);
                }
            }
            if ($ticket->quantity !== null && $ticket->soldCount() >= $ticket->quantity) {
                return response()->json(['message' => 'Ce billet est épuisé.', 'code' => 'sold_out'], 409);
            }

            return EventOrder::create([
                'event_id'       => $event->id,
                'ticket_type_id' => $ticket->id,
                'user_id'        => $user?->id,
                'ticket_name'    => $ticket->name,
                'amount_cents'   => $ticket->price_cents,
                'currency'       => $event->currency,
                'email'          => $data['email'],
                'participant'    => $data,
                'locale'         => $data['locale'],
                // Stripe exige au moins 30 minutes
                'expires_at'     => now()->addMinutes(31),
            ]);
        });

        foreach ($abandoned as $sessionId) {
            StripeCheckout::expire($sessionId);
        }

        if (!$result instanceof EventOrder) {
            return $result;
        }

        // Passeport gardé sur le disque privé, invisible de l'organisateur tant que le billet n'est pas payé
        if ($wantsLetter) {
            $this->holdInvitation($result, $data, $inv, $request);
        } else {
            self::dropUnpaidInvitation($result->event_id, $data['email']);
        }

        if ($mobile) {
            try {
                $payment = PayementGateway::create($result, Event::findOrFail($result->event_id));
            } catch (\Throwable $e) {
                report($e);
                $result->update(['status' => 'expired']);
                self::dropUnpaidInvitation($result->event_id, $data['email']);

                return response()->json(['message' => "Le service de paiement ne répond pas. Réessayez."], 502);
            }
            $result->update(['stripe_session_id' => $payment['reference']]);

            return response()->json([
                'order_id'     => $result->id,
                'session_id'   => PayementGateway::token($result->id),
                'checkout_url' => $payment['checkout_url'],
            ], 201);
        }

        try {
            $session = StripeCheckout::create($result, Event::findOrFail($result->event_id), $method);
        } catch (\Throwable $e) {
            report($e);
            $result->update(['status' => 'expired']);
            self::dropUnpaidInvitation($result->event_id, $data['email']);

            return response()->json(['message' => "Le service de paiement ne répond pas. Réessayez."], 502);
        }

        $result->update(['stripe_session_id' => $session['id']]);

        return response()->json([
            'order_id'      => $result->id,
            'session_id'    => $session['id'],
            'client_secret' => $session['client_secret'],
        ], 201);
    }

    // POST /payments/confirm : au retour de Stripe, vérifie le paiement et renvoie le billet.
    public function confirm(Request $request)
    {
        $data = $request->validate(['session_id' => 'required|string|max:255']);

        $order = str_starts_with($data['session_id'], 'mm.')
            ? PayementGateway::orderFromToken($data['session_id'])
            : EventOrder::where('stripe_session_id', $data['session_id'])->first();
        if (!$order) {
            return response()->json(['message' => 'Commande introuvable.'], 404);
        }

        try {
            return $this->settle($order);
        } catch (\Throwable $e) {
            report($e);

            return response()->json(['message' => "Le paiement n'a pas pu être vérifié. Réessayez."], 502);
        }
    }

    // GET /payments/receipt?session_id=... : reçu PDF d'une commande payée (la session sert de jeton, comme confirm)
    public function receipt(Request $request)
    {
        $data = $request->validate(['session_id' => 'required|string|max:255']);

        $order = str_starts_with($data['session_id'], 'mm.')
            ? PayementGateway::orderFromToken($data['session_id'])
            : EventOrder::where('stripe_session_id', $data['session_id'])->first();
        if (!$order || $order->status !== 'paid') {
            return response()->json(['message' => 'Reçu introuvable.'], 404);
        }
        // Demande de lettre en cours d'examen : le reçu part avec la lettre
        if (EventInvitationRequest::where('order_id', $order->id)->where('status', 'pending')->exists()) {
            return response()->json(['message' => 'Le reçu sera disponible avec votre lettre.'], 409);
        }

        return response(ReceiptPdf::pdf($order), 200, [
            'Content-Type'        => 'application/pdf',
            'Content-Disposition' => 'inline; filename="recu-' . ReceiptPdf::number($order) . '.pdf"',
        ]);
    }

    // POST /stripe/webhook : Stripe prévient que le paiement est fait, même si l'acheteur a fermé la page.
    public function webhook(Request $request)
    {
        if (!StripeCheckout::configured()) {
            return response()->json(['message' => 'Paiement non configuré.'], 503);
        }

        // Sans clé de signature, n'importe qui pourrait envoyer un faux événement : refusé hors du poste de développement.
        $secret = (string) config('services.stripe.webhook_secret');
        if ($secret === '' && !app()->environment('local', 'testing')) {
            return response()->json(['message' => 'Webhook non configuré.'], 503);
        }
        if ($secret !== '' && !StripeCheckout::validSignature($request->getContent(), $request->header('Stripe-Signature'), $secret)) {
            return response()->json(['message' => 'Signature invalide.'], 400);
        }

        $type = $request->input('type');
        $sessionId = (string) $request->input('data.object.id');

        if (in_array($type, ['checkout.session.completed', 'checkout.session.async_payment_succeeded'], true)) {
            $order = EventOrder::where('stripe_session_id', $sessionId)->first();
            if ($order) {
                // Le contenu reçu n'est pas cru sur parole : settle() redemande la session à Stripe.
                // Une erreur donne une réponse 500 et Stripe renverra l'événement.
                $this->settle($order);
            } else {
                Log::warning('Webhook Stripe : aucune commande pour la session', ['session' => $sessionId, 'type' => $type]);
            }
        } elseif ($type === 'checkout.session.expired' && $sessionId !== '') {
            // Session fermée sans paiement : la commande en attente est abandonnée.
            EventOrder::where('stripe_session_id', $sessionId)->where('status', 'pending')->update(['status' => 'expired']);
        }

        return response()->json(['received' => true]);
    }

    // GET /events/{id}/payment-methods
    public function methods($id)
    {
        $currency = (string) Event::where('id', $id)->value('currency');

        return response()->json([
            'methods' => self::methodsFor($currency),
            'rate'    => $currency === 'BRL' ? (float) config('services.payement.brl_xof') : null,
        ]);
    }

    private static function methodsFor(string $currency): array
    {
        $stripe = StripeCheckout::configured();
        $mobile = PayementGateway::configured()
            && ($currency === 'XOF' || ($currency === 'BRL' && (float) config('services.payement.brl_xof') > 0));

        return array_keys(array_filter([
            'card'   => $stripe && $currency !== 'XOF',
            'pix'    => $stripe && $currency === 'BRL' && config('services.stripe.pix'),
            'mobile' => $mobile,
        ]));
    }

    // POST /payement/webhook : le contenu reçu n'est pas signé, settle() redemande donc le statut.
    public function payementWebhook(Request $request)
    {
        $reference = (string) $request->input('reference');
        $order = str_starts_with($reference, 'PAY-')
            ? EventOrder::where('stripe_session_id', $reference)->first()
            : null;
        if ($order) {
            $this->settle($order);
        }

        return response()->json(['success' => true]);
    }

    // Peut être appelée plusieurs fois pour la même commande : un seul billet est créé.
    private function settle(EventOrder $order)
    {
        $final = in_array($order->status, ['paid', 'to_refund', 'refunded'], true);

        if (!$final && PayementGateway::handles($order)) {
            $payment = PayementGateway::status($order->stripe_session_id);
            $status = $payment['status'] ?? null;

            if ($status === 'under_review') {
                // La place reste réservée pendant la vérification de la preuve.
                if ($order->status === 'pending') {
                    $order->update(['expires_at' => now()->addHours(48)]);
                }

                return response()->json(['message' => 'Paiement en cours de vérification. Revenez sur cette page un peu plus tard.', 'code' => 'under_review'], 409);
            }
            if ($status === 'rejected') {
                $reason = $payment['rejection_reason'] ?? '';

                return response()->json(['message' => trim("Paiement refusé. {$reason}"), 'code' => 'rejected'], 409);
            }
            if ($status !== 'paid'
                // Le montant est fixé par notre serveur à la création (converti en XOF si besoin)
                || ($payment['currency'] ?? '') !== 'XOF'
                || ($order->currency === 'XOF' && (int) ($payment['amount'] ?? 0) * 100 !== $order->amount_cents)) {
                return response()->json(['message' => "Le paiement n'est pas confirmé.", 'code' => 'not_paid'], 409);
            }
        } elseif (!$final) {
            $session = StripeCheckout::retrieve($order->stripe_session_id);

            if (($session['payment_status'] ?? null) !== 'paid'
                || (int) ($session['amount_total'] ?? 0) !== $order->amount_cents
                || strtoupper($session['currency'] ?? '') !== $order->currency) {
                return response()->json(['message' => "Le paiement n'est pas confirmé.", 'code' => 'not_paid'], 409);
            }
        }

        $created = false;

        $order = DB::transaction(function () use ($order, &$created) {
            // Même ordre de verrouillage que checkout() : l'événement puis la commande.
            $event = Event::where('id', $order->event_id)->lockForUpdate()->firstOrFail();
            $order = EventOrder::where('id', $order->id)->lockForUpdate()->firstOrFail();

            if (in_array($order->status, ['paid', 'to_refund', 'refunded'], true)) {
                return $order;
            }

            $data = $order->participant;
            $registration = $order->user_id
                ? EventRegistration::where('event_id', $event->id)->where('user_id', $order->user_id)->first()
                : null;
            $registration ??= EventRegistration::where('event_id', $event->id)->where('email', $order->email)->first();

            if ($this->mustRefund($event, $order, $registration)) {
                $order->update(['status' => 'to_refund', 'paid_at' => now()]);
                // Pas de billet : la demande de lettre n'a plus lieu d'être, le passeport est effacé
                self::dropUnpaidInvitation($order->event_id, $order->email);

                return $order;
            }

            $values = ['status' => 'registered', 'checked_in_at' => null, 'entry_code' => EventRegistration::newEntryCode()] + $data;
            if ($registration) {
                $registration->update($values);
            } else {
                $registration = EventRegistration::create(
                    ['event_id' => $event->id, 'user_id' => $order->user_id] + $values
                );
            }

            $order->update(['status' => 'paid', 'paid_at' => now(), 'registration_id' => $registration->id]);
            // Demande de lettre : visible pour l'organisateur seulement une fois le billet payé
            EventInvitationRequest::where('order_id', $order->id)->where('status', 'awaiting_payment')->update(['status' => 'pending']);
            $created = true;

            return $order;
        });

        // Paiement reçu sans billet possible : remboursé tout de suite. Si Stripe échoue, la commande
        // reste « to_refund » et l'admin la rembourse depuis POST /admin/orders/{id}/refund.
        if ($order->status === 'to_refund' && !PayementGateway::handles($order)) {
            try {
                $order = OrderRefunder::refund($order, "Aucun billet n'a pu être délivré");
            } catch (\Throwable $e) {
                report($e);
            }
        }
        if ($order->status === 'refunded') {
            return response()->json([
                'message' => "Ce paiement a été remboursé : aucun billet n'est délivré.",
                'code'    => 'refunded',
            ], 409);
        }

        $registration = $order->registration_id ? EventRegistration::with('event')->find($order->registration_id) : null;

        if ($order->status === 'to_refund' || !$registration || $registration->status !== 'registered') {
            return response()->json([
                'message' => "Paiement reçu, mais aucun billet n'a pu être délivré : il sera remboursé.",
                'code'    => 'to_refund',
            ], 409);
        }

        $event = $registration->event;
        $invitation = EventInvitationRequest::where('order_id', $order->id)->first();

        // Lettre en cours d'examen : ni code QR ni billet pour l'instant, ils partent avec la lettre acceptée
        if ($invitation && $invitation->status === 'pending') {
            $sent = $created ? InvitationNotifier::awaiting($order, $invitation) : null;

            return response()->json([
                'event_id'    => $event->id,
                'full_name'   => $registration->full_name,
                'status'      => 'awaiting_letter',
                'invitation'  => 'pending',
                'email_sent'  => $sent,
                'ticket_name' => $order->ticket_name,
                'amount'      => $order->amount_cents / 100,
                'currency'    => $order->currency,
                'event'       => ['id' => $event->id, 'title' => $event->title],
            ]);
        }

        $sent = $created ? TicketMailer::send($registration, $order) : null;

        return response()->json([
            'event_id'    => $event->id,
            'entry_code'  => $registration->entry_code,
            'full_name'   => $registration->full_name,
            'status'      => $registration->status,
            'email_sent'  => $sent,
            'ticket_name' => $order->ticket_name,
            'amount'      => $order->amount_cents / 100,
            'currency'    => $order->currency,
            'invitation'  => $invitation?->status,
            'event'       => ['id' => $event->id, 'title' => $event->title],
            'receipt'     => [
                'number'  => 'AP-' . str_pad((string) $order->id, 6, '0', STR_PAD_LEFT),
                'date'    => ($order->paid_at ?? $order->updated_at)?->toIso8601String(),
                'email'   => $order->email,
                'method'  => PayementGateway::handles($order) ? 'Mobile Money' : 'Stripe',
            ],
        ]);
    }

    // Crée (ou remplace) la demande de lettre rattachée à la commande, en attente de paiement.
    private function holdInvitation(EventOrder $order, array $data, array $inv, Request $request): void
    {
        $r = EventInvitationRequest::firstOrNew(['event_id' => $order->event_id, 'email' => $data['email']]);
        $old = $r->passport_path;

        $r->fill([
            'user_id'             => $order->user_id,
            'order_id'            => $order->id,
            'status'              => 'awaiting_payment',
            'refusal_reason'      => null,
            'last_name'           => $data['last_name'],
            'first_names'         => $data['first_names'],
            'nationality'         => $data['nationality'],
            'residence_country'   => $data['residence_country'],
            'residence_city'      => $data['residence_city'],
            'phone'               => $data['phone'],
            'passport_number'     => strtoupper($inv['passport_number']),
            'passport_issued_on'  => $inv['passport_issued_on'],
            'passport_expires_on' => $inv['passport_expires_on'],
            // Disque privé : aucune adresse publique
            'passport_path'       => $request->file('passport_file')->store('passports/' . $order->event_id, 'local'),
            'locale'              => $data['locale'],
            'consent_at'          => now(),
        ])->save();

        if ($old) {
            Storage::disk('local')->delete($old);
        }
    }

    // Efface une demande de lettre jamais payée (essai abandonné, remplacé ou sans billet possible).
    private static function dropUnpaidInvitation($eventId, string $email): void
    {
        $r = EventInvitationRequest::where('event_id', $eventId)->where('email', $email)->where('status', 'awaiting_payment')->first();
        if (!$r) {
            return;
        }
        if ($r->passport_path) {
            Storage::disk('local')->delete($r->passport_path);
        }
        $r->delete();
    }

    // Événement fermé entre-temps, billet déjà obtenu autrement, ou plus de place.
    private function mustRefund(Event $event, EventOrder $order, ?EventRegistration $registration): bool
    {
        if ($event->status === 'cancelled' || $event->status === 'rejected' || $event->status === 'unpublished') {
            return true;
        }
        if ($registration && $registration->status === 'registered') {
            return true;
        }
        if ($event->capacity !== null) {
            $others = EventRegistration::where('event_id', $event->id)->where('status', 'registered')->count()
                + EventOrder::where('event_id', $event->id)->holding()->where('id', '!=', $order->id)->count();
            if ($others >= $event->capacity) {
                return true;
            }
        }
        $ticket = $order->ticket_type_id ? $event->tickets()->find($order->ticket_type_id) : null;

        return $ticket && $ticket->quantity !== null && $ticket->soldCount($order->id) >= $ticket->quantity;
    }
}
