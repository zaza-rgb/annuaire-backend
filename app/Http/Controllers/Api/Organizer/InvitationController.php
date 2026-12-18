<?php

namespace App\Http\Controllers\Api\Organizer;

use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Models\EventInvitationRequest;
use App\Models\EventOrder;
use App\Models\EventRegistration;
use App\Services\InvitationLetter;
use App\Services\InvitationNotifier;
use App\Services\OrderRefunder;
use App\Services\PayementGateway;
use App\Services\TicketMailer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;

class InvitationController extends Controller
{
    public function index(Request $request, $id)
    {
        $event = $this->event($request, $id);

        // Une demande de billet payant reste invisible tant que le paiement n'est pas reçu
        $items = EventInvitationRequest::where('event_id', $event->id)->where('status', '!=', 'awaiting_payment')->latest()->get();
        $orders = EventOrder::whereIn('id', $items->pluck('order_id')->filter())->pluck('status', 'id');

        return response()->json($items->map(fn ($r) => $r->toArray() + [
            'paid_ticket' => (bool) $r->order_id,
            'order_status' => $r->order_id ? ($orders[$r->order_id] ?? null) : null,
        ])->values());
    }

    public function passport(Request $request, $id, $invitationId)
    {
        $r = $this->invitation($request, $id, $invitationId);
        $this->log($request, $r, 'numero');

        return response()->json($r->only(['passport_number', 'passport_issued_on', 'passport_expires_on']));
    }

    public function file(Request $request, $id, $invitationId)
    {
        $r = $this->invitation($request, $id, $invitationId);
        $this->log($request, $r, 'copie');

        return Storage::disk('local')->download($r->passport_path, 'passeport-' . $r->id . '.' . pathinfo($r->passport_path, PATHINFO_EXTENSION));
    }

    public function letter(Request $request, $id, $invitationId)
    {
        $r = $this->invitation($request, $id, $invitationId);
        abort_unless($r->status === 'accepted', 409, "La demande n'est pas acceptée.");
        $this->log($request, $r, 'lettre');

        return response(InvitationLetter::pdf($r), 200, ['Content-Type' => 'application/pdf']);
    }

    // Accepter (ou renvoyer la lettre d'une demande déjà acceptée)
    public function accept(Request $request, $id, $invitationId)
    {
        $r = $this->invitation($request, $id, $invitationId);
        abort_if($r->status === 'refused', 409, 'Cette demande a été refusée.');
        abort_if($r->event->status !== 'approved' || $r->event->ends_at->isPast(), 409, 'Événement terminé ou non publié.');

        // Billet payant : la place et le paiement existent déjà, on envoie lettre, reçu et code QR ensemble
        if ($r->order_id) {
            return $this->acceptPaid($r);
        }

        $registration = DB::transaction(function () use ($r) {
            $event = Event::lockForUpdate()->find($r->event_id);
            $reg = EventRegistration::where('event_id', $event->id)->where('email', $r->email)->first();

            if (!$reg || $reg->status !== 'registered') {
                $taken = EventRegistration::where('event_id', $event->id)->where('status', 'registered')->count();
                abort_if($event->capacity !== null && $taken >= $event->capacity, 409, 'Événement complet.');

                $data = $r->only(['user_id', 'last_name', 'first_names', 'nationality', 'residence_country',
                    'residence_city', 'email', 'phone', 'consent_at', 'locale']) + [
                    'event_id' => $event->id, 'status' => 'registered', 'checked_in_at' => null,
                    'full_name' => $r->last_name . ' ' . $r->first_names,
                    'entry_code' => EventRegistration::newEntryCode(),
                ];
                $reg ? $reg->update($data) : $reg = EventRegistration::create($data);
            }
            $r->update(['status' => 'accepted']);

            return $reg;
        });

        $ticket = TicketMailer::send($registration->load('event'));
        $sent = $this->mail($r, 'Votre invitation / Your invitation / Seu convite',
            e($r->event->title), InvitationLetter::pdf($r));

        return response()->json(['email_sent' => $ticket && $sent]);
    }

    public function refuse(Request $request, $id, $invitationId)
    {
        $data = $request->validate(['reason' => 'required|string|max:500'], ['reason.required' => 'Le motif est obligatoire.']);
        $r = $this->invitation($request, $id, $invitationId);
        abort_unless($r->status === 'pending', 409, 'Cette demande est déjà traitée.');
        $r->update(['status' => 'refused', 'refusal_reason' => $data['reason']]);

        // Billet payant : la commande passe à rembourser, le billet est annulé (aucun code QR n'a été émis)
        $refund = $r->order_id ? $this->refundPaid($r) : null;
        $note = $refund ? '<br><br>' . e(InvitationNotifier::refundNote($r->locale)) : '';

        $sent = $this->mail($r, 'Invitation refusée / declined / recusada',
            e($r->event->title) . '<br>' . nl2br(e($data['reason'])) . $note);

        return response()->json(['email_sent' => $sent, 'refund' => $refund]);
    }

    private function acceptPaid(EventInvitationRequest $r)
    {
        $order = EventOrder::find($r->order_id);
        $registration = $order?->registration_id ? EventRegistration::with('event')->find($order->registration_id) : null;
        abort_unless($order && $order->status === 'paid' && $registration && $registration->status === 'registered',
            409, "Le paiement de cette demande n'est plus valide.");

        $r->update(['status' => 'accepted']);
        $sent = TicketMailer::send($registration, $order, InvitationLetter::pdf($r));

        return response()->json(['email_sent' => $sent]);
    }

    // Renvoie 'refunded' (Stripe, automatique) ou 'to_refund' (à faire depuis « Ventes », ex. Mobile Money)
    private function refundPaid(EventInvitationRequest $r): ?string
    {
        $order = EventOrder::find($r->order_id);
        if (!$order || !in_array($order->status, ['paid', 'to_refund'], true)) {
            return null;
        }

        if ($order->status === 'paid') {
            $order->update(['status' => 'to_refund']);
        }
        EventRegistration::where('id', $order->registration_id)->update(['status' => 'cancelled']);

        // Mobile Money : l'admin envoie l'argent à la main depuis « Ventes »
        if (!PayementGateway::handles($order)) {
            try {
                return OrderRefunder::refund($order->fresh(), "Demande d'invitation refusée")->status;
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return 'to_refund';
    }

    private function mail(EventInvitationRequest $r, string $subject, string $html, ?string $pdf = null): bool
    {
        try {
            Mail::html('<p>' . $html . '</p>', function ($m) use ($r, $subject, $pdf) {
                $m->to($r->email)->subject($subject);
                if ($pdf) {
                    $m->attachData($pdf, 'invitation.pdf', ['mime' => 'application/pdf']);
                }
            });

            return true;
        } catch (\Throwable $e) {
            Log::error('E-mail invitation non envoyé : ' . $e->getMessage(), ['demande' => $r->id]);

            return false;
        }
    }

    private function event(Request $request, $id): Event
    {
        return Event::where('id', $id)->where('organizer_id', $request->user()->id)->firstOrFail();
    }

    private function invitation(Request $request, $id, $invitationId): EventInvitationRequest
    {
        return EventInvitationRequest::where('event_id', $this->event($request, $id)->id)
            ->where('status', '!=', 'awaiting_payment')->findOrFail($invitationId);
    }

    private function log(Request $request, EventInvitationRequest $r, string $action): void
    {
        DB::table('invitation_passport_accesses')->insert([
            'invitation_request_id' => $r->id, 'user_id' => $request->user()->id,
            'action' => $action, 'created_at' => now(),
        ]);
    }
}
