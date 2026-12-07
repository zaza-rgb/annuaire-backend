<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Business;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class MerchantStatsController extends Controller
{
    private const PERIODS = ['7d', 'month', '6m', '12m'];

    // GET /api/v1/my-stats?period=7d|month|6m|12m : statistiques de la fiche du commerçant connecté
    public function index(Request $request)
    {
        $period = $request->query('period', 'month');
        if (!in_array($period, self::PERIODS, true)) {
            $period = 'month';
        }

        [$start, $end, $prevStart, $prevEnd, $granularity] = $this->range($period);

        $business = Business::where('owner_id', $request->user()->id)
            ->where('status', '!=', 'rejected')
            ->orderBy('id')
            ->first();

        $buckets = $this->emptyBuckets($start, $end, $granularity);

        if (!$business) {
            return response()->json([
                'business_id' => null,
                'period'      => $period,
                'granularity' => $granularity,
                'range'       => ['start' => $start->toDateString(), 'end' => $end->toDateString()],
                'kpis'        => [
                    'visits'        => ['value' => 0, 'previous' => 0],
                    'consultations' => ['value' => 0, 'previous' => 0],
                    'rating'        => ['value' => null, 'previous' => null, 'count' => 0],
                    'messages'      => ['value' => 0, 'previous' => 0],
                ],
                'series'      => array_values($buckets),
                'actions'     => ['calls' => 0, 'conversations' => 0, 'favorites' => 0, 'reviews' => 0],
            ]);
        }

        $id = $business->id;

        // Courbe : visites et consultations par jour (ou par mois pour les longues périodes)
        $rows = DB::table('business_views')
            ->selectRaw('DATE(created_at) as d, type, COUNT(*) as n')
            ->where('business_id', $id)
            ->whereBetween('created_at', [$start, $end])
            ->groupBy('d', 'type')
            ->get();

        foreach ($rows as $row) {
            $key = $granularity === 'month' ? substr($row->d, 0, 7) : $row->d;
            if (!isset($buckets[$key])) {
                continue;
            }
            if ($row->type === 'view') {
                $buckets[$key]['views'] += (int) $row->n;
            } else {
                $buckets[$key]['contacts'] += (int) $row->n;
            }
        }

        // Note moyenne : tous les avis validés, comparée à la note avant le début de la période
        $reviews = DB::table('reviews')->where('business_id', $id)->where('status', 'approved');
        $ratingNow    = (clone $reviews)->avg('rating');
        $ratingBefore = (clone $reviews)->where('created_at', '<', $start)->avg('rating');
        $ratingCount  = (clone $reviews)->count();

        return response()->json([
            'business_id' => $id,
            'period'      => $period,
            'granularity' => $granularity,
            'range'       => ['start' => $start->toDateString(), 'end' => $end->toDateString()],
            'kpis'        => [
                'visits' => [
                    'value'    => $this->countViews($id, ['view'], $start, $end),
                    'previous' => $this->countViews($id, ['view'], $prevStart, $prevEnd),
                ],
                'consultations' => [
                    'value'    => $this->countViews($id, ['call', 'message'], $start, $end),
                    'previous' => $this->countViews($id, ['call', 'message'], $prevStart, $prevEnd),
                ],
                'rating' => [
                    'value'    => $ratingNow !== null ? round((float) $ratingNow, 1) : null,
                    'previous' => $ratingBefore !== null ? round((float) $ratingBefore, 1) : null,
                    'count'    => $ratingCount,
                ],
                'messages' => [
                    'value'    => $this->countMessages($business, $start, $end),
                    'previous' => $this->countMessages($business, $prevStart, $prevEnd),
                ],
            ],
            'series'  => array_values($buckets),
            // Ce que font les visiteurs : appels, nouvelles conversations, favoris, avis validés
            'actions' => [
                'calls'         => $this->countViews($id, ['call'], $start, $end),
                'conversations' => DB::table('conversations')->where('business_id', $id)->whereBetween('created_at', [$start, $end])->count(),
                'favorites'     => DB::table('favorites')->where('business_id', $id)->whereBetween('created_at', [$start, $end])->count(),
                'reviews'       => (clone $reviews)->whereBetween('created_at', [$start, $end])->count(),
            ],
        ]);
    }

    // Début et fin de la période, période précédente à comparer, et pas de la courbe
    private function range(string $period): array
    {
        $now = now();
        $end = $now->copy();

        switch ($period) {
            case '7d':
                $start     = $now->copy()->subDays(6)->startOfDay();
                $prevStart = $start->copy()->subDays(7);
                $prevEnd   = $start->copy()->subSecond();
                return [$start, $end, $prevStart, $prevEnd, 'day'];

            case '6m':
            case '12m':
                $n         = $period === '6m' ? 6 : 12;
                $start     = $now->copy()->startOfMonth()->subMonthsNoOverflow($n - 1);
                $prevStart = $start->copy()->subMonthsNoOverflow($n);
                $prevEnd   = $start->copy()->subSecond();
                return [$start, $end, $prevStart, $prevEnd, 'month'];

            default: // month : depuis le 1er du mois, comparé au même nombre de jours au début du mois précédent
                $start     = $now->copy()->startOfMonth();
                $prevStart = $start->copy()->subMonthNoOverflow();
                $prevEnd   = $prevStart->copy()->addSeconds($end->timestamp - $start->timestamp);
                // Le mois précédent peut être plus court (ex. le 31) : on s'arrête à sa fin
                if ($prevEnd->gte($start)) {
                    $prevEnd = $start->copy()->subSecond();
                }
                return [$start, $end, $prevStart, $prevEnd, 'day'];
        }
    }

    // Une case par jour (ou par mois), à zéro au départ
    private function emptyBuckets($start, $end, string $granularity): array
    {
        $buckets = [];
        $d = $start->copy();

        while ($d->lte($end)) {
            $key = $granularity === 'month' ? $d->format('Y-m') : $d->format('Y-m-d');
            $buckets[$key] = ['key' => $key, 'views' => 0, 'contacts' => 0];
            $granularity === 'month' ? $d->addMonthNoOverflow() : $d->addDay();
        }

        return $buckets;
    }

    private function countViews($businessId, array $types, $from, $to): int
    {
        return DB::table('business_views')
            ->where('business_id', $businessId)
            ->whereIn('type', $types)
            ->whereBetween('created_at', [$from, $to])
            ->count();
    }

    // Messages reçus : envoyés dans les conversations de la fiche par quelqu'un d'autre que le propriétaire
    // (si l'auteur d'un message s'appelle autrement dans la table messages, ex. sender_id, adapter ici)
    private function countMessages($business, $from, $to): int
    {
        return DB::table('messages')
            ->join('conversations', 'conversations.id', '=', 'messages.conversation_id')
            ->where('conversations.business_id', $business->id)
            ->where('messages.user_id', '!=', $business->owner_id)
            ->whereBetween('messages.created_at', [$from, $to])
            ->count();
    }
}
