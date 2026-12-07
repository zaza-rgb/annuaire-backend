<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Review;
use App\Models\ReviewReport;
use Illuminate\Http\Request;

class ReviewReportController extends Controller
{
    // POST /api/reviews/{id}/reports : signaler un avis publié
    public function store(Request $request, $id)
    {
        // Seuls les avis publiés peuvent être signalés
        $review = Review::where('status', 'approved')->find($id);

        if (!$review) {
            return response()->json(['message' => 'Avis introuvable.'], 404);
        }

        $data = $request->validate([
            'reason'  => ['required', 'in:insult,fake,spam,off_topic,other'],
            'comment' => ['nullable', 'string', 'max:1000'],
        ]);

        $user = $request->user();

        // On ne signale pas son propre avis
        if ((int) $review->user_id === (int) $user->id) {
            return response()->json(['message' => 'Vous ne pouvez pas signaler votre propre avis.'], 403);
        }

        // Une seule demande ouverte par personne et par avis
        $alreadyOpen = ReviewReport::where('review_id', $review->id)
            ->where('user_id', $user->id)
            ->where('status', 'open')
            ->exists();

        if ($alreadyOpen) {
            return response()->json(['message' => 'Vous avez déjà signalé cet avis : votre signalement est en cours de traitement.'], 409);
        }

        $report = new ReviewReport($data);
        $report->review_id = $review->id;   // fixés par le serveur
        $report->user_id   = $user->id;
        $report->status    = 'open';
        $report->save();

        return response()->json($report, 201);
    }
}