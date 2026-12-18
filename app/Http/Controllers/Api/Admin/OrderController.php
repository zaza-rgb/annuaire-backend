<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Models\EventOrder;
use App\Models\EventRegistration;
use App\Services\OrderRefunder;
use Illuminate\Http\Request;

// Lot G : suivi des ventes et remboursements des billets payés.
class OrderController extends Controller
{
    // GET /api/v1/admin/orders?status=&event_id=&per_page= : commandes et totaux par statut et par devise.
    public function index(Request $request)
    {
        $data = $request->validate([
            'status'   => 'nullable|in:pending,paid,expired,to_refund,refunded',
            'event_id' => 'nullable|integer',
            'per_page' => 'nullable|integer|min:1|max:100',
        ]);

        $base = EventOrder::query()->when($data['event_id'] ?? null, fn ($q, $id) => $q->where('event_id', $id));

        $totals = (clone $base)
            ->selectRaw('status, currency, COUNT(*) as orders, SUM(amount_cents) as cents')
            ->groupBy('status', 'currency')
            ->get()
            ->map(fn ($row) => [
                'status'   => $row->status,
                'currency' => $row->currency,
                'orders'   => (int) $row->orders,
                'amount'   => ((int) $row->cents) / 100,
            ])
            ->values();

        $orders = (clone $base)
            ->when($data['status'] ?? null, fn ($q, $status) => $q->where('status', $status))
            ->orderByDesc('id')
            ->paginate($data['per_page'] ?? 20);

        $events = Event::whereIn('id', $orders->pluck('event_id'))->get(['id', 'title'])->keyBy('id');

        $orders->through(fn ($order) => [
            'id'            => $order->id,
            'event'         => ['id' => $order->event_id, 'title' => $events->get($order->event_id)?->title],
            'ticket_name'   => $order->ticket_name,
            'amount'        => $order->amount_cents / 100,
            'currency'      => $order->currency,
            'email'         => $order->email,
            'full_name'     => $order->participant['full_name'] ?? null,
            'status'        => $order->status,
            'paid_at'       => $order->paid_at?->format('Y-m-d H:i:s'),
            'refunded_at'   => $order->refunded_at?->format('Y-m-d H:i:s'),
            'refund_reason' => $order->refund_reason,
            'receipt_url'   => \App\Services\PayementGateway::handles($order)
                ? \App\Services\PayementGateway::receiptUrl($order->stripe_session_id) : null,
        ]);

        return response()->json(['totals' => $totals, 'orders' => $orders]);
    }

    // POST /api/v1/admin/orders/{id}/refund : rembourse la totalité et annule le billet.
    public function refund(Request $request, $id)
    {
        $data = $request->validate(['reason' => 'nullable|string|max:255']);

        $order = EventOrder::find($id);
        if (!$order) {
            return response()->json(['message' => 'Commande introuvable.'], 404);
        }
        if ($order->status === 'refunded') {
            return response()->json(['message' => 'Cette commande est déjà remboursée.', 'code' => 'already_refunded'], 409);
        }
        if (!in_array($order->status, ['paid', 'to_refund'], true)) {
            return response()->json(['message' => "Cette commande n'est pas payée.", 'code' => 'not_refundable'], 409);
        }

        $registration = $order->registration_id ? EventRegistration::find($order->registration_id) : null;
        if ($registration && $registration->checked_in_at) {
            return response()->json(['message' => 'Le participant est déjà entré : remboursement refusé.', 'code' => 'checked_in'], 409);
        }

        try {
            $order = OrderRefunder::refund($order, $data['reason'] ?? null);
        } catch (\Throwable $e) {
            report($e);

            return response()->json(['message' => 'Le remboursement a échoué. Réessayez.'], 502);
        }

        return response()->json([
            'id'          => $order->id,
            'status'      => $order->status,
            'refunded_at' => $order->refunded_at?->format('Y-m-d H:i:s'),
        ]);
    }
}
