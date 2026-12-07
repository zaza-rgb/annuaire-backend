<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\Review;
use App\Notifications\MerchantNotification;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class ReviewController extends Controller
{
    // POST /api/businesses/{id}/reviews : laisser un avis et une note (publié tout de suite)
    public function store(Request $request, $id)
    {
        $business = Business::where('status', 'approved')->findOrFail($id);

        $data = $request->validate([
            'rating'  => ['required', 'integer', 'between:1,5'],
            'comment' => ['nullable', 'string', 'max:2000'],
        ]);

        $user = $request->user();

        // Un commerçant ne peut pas noter son propre commerce
        if ($business->owner_id !== null && (int) $business->owner_id === (int) $user->id) {
            return response()->json(['message' => 'Vous ne pouvez pas noter votre propre commerce.'], 403);
        }

        // Un seul avis par utilisateur et par commerce
        $alreadyReviewed = Review::where('business_id', $business->id)
            ->where('user_id', $user->id)
            ->exists();

        if ($alreadyReviewed) {
            return response()->json(['message' => 'Vous avez déjà laissé un avis pour ce commerce.'], 409);
        }

        $review = new Review($data);
        $review->business_id = $business->id;   // fixés par le serveur
        $review->user_id     = $user->id;
        $review->status      = 'approved';      // publié dès l'envoi, modéré ensuite par signalement
        $review->save();

        // Notification « Nouvel avis » au propriétaire de la fiche (jamais sans propriétaire).
        // Un échec d'envoi ne doit pas empêcher la création de l'avis.
        if ($business->owner_id !== null) {
            try {
                $business->owner?->notify(new MerchantNotification('review_created', [
                    'business_id'   => $business->id,
                    'business_name' => $business->name,
                    'review_id'     => $review->id,
                    'rating'        => (int) $review->rating,
                ]));
            } catch (\Throwable $e) {
                Log::warning('Notification review_created non envoyée : ' . $e->getMessage());
            }
        }

        return response()->json($review, 201);
    }

    // GET /api/my-reviews : avis publiés de la fiche du commerçant connecté
    // Paramètres : filter = all | unanswered | answered, page, per_page (10 par défaut, 50 max)
    public function mine(Request $request)
    {
        $business = Business::where('owner_id', $request->user()->id)
            ->where('status', '!=', 'rejected')
            ->orderBy('id')
            ->first();

        $distribution = [5 => 0, 4 => 0, 3 => 0, 2 => 0, 1 => 0];

        if (!$business) {
            return response()->json([
                'business_id' => null,
                'summary'     => ['count' => 0, 'average' => null, 'unanswered' => 0, 'distribution' => $distribution],
                'reviews'     => ['data' => [], 'current_page' => 1, 'last_page' => 1, 'total' => 0],
            ]);
        }

        // Seuls les avis publiés (approved) sont visibles : un avis masqué par l'admin est exclu
        $base = Review::where('business_id', $business->id)->where('status', 'approved');

        $count      = (clone $base)->count();
        $average    = (clone $base)->avg('rating');
        $unanswered = (clone $base)->whereNull('merchant_reply')->count();
        $perRating  = (clone $base)->selectRaw('rating, COUNT(*) as total')->groupBy('rating')->pluck('total', 'rating');

        foreach ($distribution as $stars => $n) {
            $distribution[$stars] = (int) ($perRating[$stars] ?? 0);
        }

        $query = (clone $base)
            ->with([
                'user:id,name',
                'photos' => fn ($q) => $q->where('status', 'approved')->select('id', 'review_id', 'file_path'),
            ])
            ->latest();

        $filter = $request->query('filter', 'all');
        if ($filter === 'unanswered') {
            $query->whereNull('merchant_reply');
        } elseif ($filter === 'answered') {
            $query->whereNotNull('merchant_reply');
        }

        $perPage = min(max((int) $request->query('per_page', 10), 1), 50);

        return response()->json([
            'business_id' => $business->id,
            'summary'     => [
                'count'        => $count,
                'average'      => $average !== null ? round((float) $average, 1) : null,
                'unanswered'   => $unanswered,
                'distribution' => $distribution,
            ],
            'reviews'     => $query->paginate($perPage),
        ]);
    }

    // PATCH /api/reviews/{id}/reply : le commerçant répond à un avis (ou modifie sa réponse)
    public function reply(Request $request, $id)
    {
        $review = Review::findOrFail($id);

        // Un avis masqué n'est pas visible : on ne peut pas y répondre
        if ($review->status !== 'approved') {
            return response()->json(['message' => 'Avis introuvable.'], 404);
        }

        // Seul le propriétaire du commerce concerné peut répondre
        $ownerId = $review->business()->value('owner_id');
        if ((int) $ownerId !== (int) $request->user()->id) {
            return response()->json([
                'message' => 'Seul le propriétaire du commerce peut répondre à cet avis.',
            ], 403);
        }

        $data = $request->validate([
            'reply' => ['required', 'string', 'max:2000'],
        ]);

        $review->merchant_reply = $data['reply'];
        $review->replied_at = now();
        $review->save();

        return response()->json($review);
    }

    // DELETE /api/reviews/{id}/reply : le commerçant retire sa réponse
    public function destroyReply(Request $request, $id)
    {
        $review = Review::findOrFail($id);

        if ($review->status !== 'approved') {
            return response()->json(['message' => 'Avis introuvable.'], 404);
        }

        $ownerId = $review->business()->value('owner_id');
        if ((int) $ownerId !== (int) $request->user()->id) {
            return response()->json([
                'message' => 'Seul le propriétaire du commerce peut supprimer cette réponse.',
            ], 403);
        }

        if ($review->merchant_reply === null) {
            return response()->json(['message' => 'Cet avis n\'a pas de réponse.'], 422);
        }

        $review->merchant_reply = null;
        $review->replied_at = null;
        $review->save();

        return response()->json($review);
    }
}