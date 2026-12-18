<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Models\EventOrder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

// Reversements : ce qu'AfroPonte doit à chaque organisateur après les ventes.
class PayoutController extends Controller
{
    public function mine(Request $request)
    {
        return response()->json(['data' => $this->rows($request->user()->id)]);
    }

    public function index()
    {
        return response()->json(['data' => $this->rows()]);
    }

    // L'admin a envoyé l'argent à la main : on l'enregistre.
    public function store(Request $request)
    {
        $data = $request->validate([
            'event_id'  => 'required|integer',
            'currency'  => 'required|string|size:3',
            'amount'    => 'required|numeric|min:0.01',
            'reference' => 'required|string|max:100',
        ]);

        return DB::transaction(function () use ($request, $data) {
            // Verrou : deux clics ne paient pas deux fois
            Event::whereKey($data['event_id'])->lockForUpdate()->firstOrFail();
            $row = collect($this->rows(null, $data['event_id']))->firstWhere('currency', $data['currency']);

            if (!$row || !$row['ended'] || $row['due'] <= 0 || abs($row['due'] - $data['amount']) > 0.001) {
                return response()->json(['message' => "Le montant dû a changé ou l'événement n'est pas terminé. Actualisez la page."], 409);
            }

            DB::table('event_payouts')->insert([
                'event_id' => $data['event_id'], 'currency' => $data['currency'],
                'amount_cents' => (int) round($data['amount'] * 100), 'reference' => $data['reference'],
                'paid_by' => $request->user()->id, 'created_at' => now(), 'updated_at' => now(),
            ]);

            return response()->json(['success' => true], 201);
        });
    }

    private function rows(?int $organizerId = null, ?int $eventId = null): array
    {
        $sales = EventOrder::where('status', 'paid')
            ->when($eventId, fn ($q) => $q->where('event_id', $eventId))
            ->when($organizerId, fn ($q) => $q->whereIn('event_id', Event::where('organizer_id', $organizerId)->select('id')))
            ->groupBy('event_id', 'currency')
            ->selectRaw('event_id, currency, COUNT(*) as tickets, SUM(amount_cents) as gross, SUM(CASE WHEN stripe_session_id LIKE \'PAY-%\' THEN amount_cents ELSE 0 END) as mobile')
            ->get();

        $events = Event::with('organizer')->whereIn('id', $sales->pluck('event_id'))->get()->keyBy('id');
        $payouts = DB::table('event_payouts')->whereIn('event_id', $sales->pluck('event_id'))->orderBy('id')->get();

        return $sales->map(function ($sale) use ($events, $payouts) {
            $event = $events->get($sale->event_id);
            $gross = (int) $sale->gross;
            // Frais de la passerelle sur les seules ventes Mobile Money
            $fee = (int) round((int) $sale->mobile * (float) config('afroponte.gateway_fees.XOF', 0) / 100);
            $commission = (int) round($gross * (float) config('afroponte.commission') / 100);
            $done = $payouts->where('event_id', $sale->event_id)->where('currency', $sale->currency);
            $paid = (int) $done->sum('amount_cents');

            return [
                'event_id'   => (int) $sale->event_id,
                'event'      => $event?->title,
                'organizer'  => $event?->organizer?->name,
                'ended'      => (bool) $event?->ends_at?->isPast(),
                'currency'   => $sale->currency,
                'tickets'    => (int) $sale->tickets,
                'gross'      => $gross / 100,
                'fee'        => $fee / 100,
                'commission' => $commission / 100,
                'paid'       => $paid / 100,
                'due'        => ($gross - $fee - $commission - $paid) / 100,
                'references' => $done->pluck('reference')->implode(', '),
            ];
        })->values()->all();
    }
}
