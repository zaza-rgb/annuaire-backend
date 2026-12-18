<?php

namespace App\Console\Commands;

use App\Models\EventInvitationRequest;
use App\Models\EventOrder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

// Supprime les données de passeport : demandes jamais payées, puis 90 jours après la fin de l'événement.
class PurgeInvitationData extends Command
{
    protected $signature = 'invitations:purge {--days=90 : jours de conservation après la fin de l\'événement}';

    protected $description = 'Supprime les passeports des demandes non payées et des événements terminés depuis longtemps';

    public function handle(): int
    {
        // 1. Demandes jamais payées (paiement abandonné ou expiré)
        $live = EventOrder::where('status', 'pending')->select('id');
        $unpaid = EventInvitationRequest::where('status', 'awaiting_payment')
            ->where(function ($q) use ($live) {
                $q->whereNull('order_id')
                    ->orWhereNotIn('order_id', $live)
                    ->orWhere('created_at', '<', now()->subDays(3));
            })->get();
        foreach ($unpaid as $r) {
            if ($r->passport_path) {
                Storage::disk('local')->delete($r->passport_path);
            }
            $r->delete();
        }

        // 2. Conservation limitée après l'événement
        $days = (int) $this->option('days');
        $old = EventInvitationRequest::where('passport_path', '!=', '')
            ->whereHas('event', fn ($q) => $q->where('ends_at', '<', now()->subDays($days)))
            ->get();
        foreach ($old as $r) {
            Storage::disk('local')->delete($r->passport_path);
            $r->update(['passport_number' => '', 'passport_issued_on' => '', 'passport_expires_on' => '', 'passport_path' => '']);
        }

        $this->info("Demandes non payées supprimées : {$unpaid->count()} ; passeports effacés : {$old->count()}.");

        return self::SUCCESS;
    }
}
