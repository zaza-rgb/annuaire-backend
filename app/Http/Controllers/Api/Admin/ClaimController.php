<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\Claim;
use App\Models\User;
use App\Notifications\MerchantNotification;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ClaimController extends Controller
{
    // GET /api/admin/claims?status=pending : revendications à examiner
    public function index(Request $request)
    {
        $data = $request->validate([
            'status'   => ['nullable', 'in:pending,approved,rejected'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = Claim::with([
                'business:id,name,city,owner_id',
                'user:id,name,email',
            ])
            ->where('status', $data['status'] ?? 'pending')
            ->oldest();   // les plus anciennes demandes en premier

        return response()->json($query->paginate($data['per_page'] ?? 20));
    }

    // PATCH /api/admin/claims/{id} : accepter ou refuser une revendication
    public function update(Request $request, $id)
    {
        $claim = Claim::findOrFail($id);

        $data = $request->validate([
            'status' => ['required', 'in:approved,rejected'],
        ]);

        if ($claim->status !== 'pending') {
            return response()->json(['message' => 'Cette revendication a déjà été traitée.'], 409);
        }

        if ($data['status'] === 'approved') {
            $business = Business::findOrFail($claim->business_id);

            if ($business->owner_id !== null) {
                return response()->json(['message' => 'Cette fiche a déjà un propriétaire.'], 409);
            }

            $autoRejected = collect();

            DB::transaction(function () use ($claim, $business, &$autoRejected) {
                $business->owner_id = $claim->user_id;
                $business->save();

                $claim->status = 'approved';
                $claim->save();

                // Les autres demandes en attente sur cette fiche sont refusées
                $autoRejected = Claim::where('business_id', $business->id)
                    ->where('id', '!=', $claim->id)
                    ->where('status', 'pending')
                    ->get();

                Claim::whereIn('id', $autoRejected->pluck('id'))
                    ->update(['status' => 'rejected']);
            });

            // Notifications après l'enregistrement : l'auteur de la demande acceptée,
            // puis chaque auteur d'une demande refusée automatiquement.
            $values = ['business_id' => $business->id, 'business_name' => $business->name];

            $this->notifier($claim->user, 'claim_approved', $values + ['claim_id' => $claim->id]);

            foreach ($autoRejected as $other) {
                $this->notifier($other->user, 'claim_rejected', $values + ['claim_id' => $other->id]);
            }
        } else {
            $claim->status = 'rejected';
            $claim->save();

            $business = Business::find($claim->business_id);

            $this->notifier($claim->user, 'claim_rejected', [
                'business_id'   => $claim->business_id,
                'business_name' => $business?->name,
                'claim_id'      => $claim->id,
            ]);
        }

        return response()->json($claim);
    }

    /**
     * Envoie une notification sans jamais bloquer l'action de l'administrateur.
     */
    private function notifier(?User $user, string $kind, array $values): void
    {
        if (!$user) {
            return;
        }

        try {
            $user->notify(new MerchantNotification($kind, $values));
        } catch (\Throwable $e) {
            Log::warning("Notification $kind non envoyée : " . $e->getMessage());
        }
    }
}