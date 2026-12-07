<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\ReviewReport;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ReviewReportController extends Controller
{
    private function relations(): array
    {
        return [
            'review:id,business_id,user_id,rating,comment,status',
            'review.user:id,name',
            'review.business:id,name,city',
            'user:id,name,email',
        ];
    }

    // GET /api/admin/review-reports?status=open
    public function index(Request $request)
    {
        $data = $request->validate([
            'status'   => ['nullable', 'in:open,resolved,dismissed'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        return ReviewReport::with($this->relations())
            ->where('status', $data['status'] ?? 'open')
            ->oldest()
            ->paginate($data['per_page'] ?? 20);
    }

    // PATCH /api/admin/review-reports/{id} : { "action": "hide" | "dismiss" }
    public function update(Request $request, $id)
    {
        $data = $request->validate([
            'action' => ['required', 'in:hide,dismiss'],
        ]);

        $report = ReviewReport::find($id);

        if (!$report) {
            return response()->json(['message' => 'Signalement introuvable.'], 404);
        }

        if ($report->status !== 'open') {
            return response()->json(['message' => 'Ce signalement a déjà été traité.'], 409);
        }

        DB::transaction(function () use ($report, $data) {
            if ($data['action'] === 'hide') {
                // Masquer l'avis et clore tous ses signalements ouverts
                $report->review()->update(['status' => 'rejected']);
                ReviewReport::where('review_id', $report->review_id)
                    ->where('status', 'open')
                    ->update(['status' => 'resolved']);
            } else {
                $report->status = 'dismissed';
                $report->save();
            }
        });

        return $report->fresh()->load($this->relations());
    }
}