<?php

namespace App\Console\Commands;

use App\Models\EventInvitationRequest;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

class EffacerPasseports extends Command
{
    protected $signature = 'invitations:effacer {--simuler : compte sans rien effacer}';

    protected $description = "Efface les données de passeport 90 jours après la fin de l'événement";

    public function handle(): int
    {
        $query = EventInvitationRequest::where('passport_path', '!=', '')
            ->whereHas('event', fn ($q) => $q->where('ends_at', '<', now()->subDays(90)));

        if ($this->option('simuler')) {
            $this->info($query->count() . ' demande(s) à effacer.');

            return self::SUCCESS;
        }

        $count = 0;
        foreach ($query->get() as $r) {
            Storage::disk('local')->delete($r->passport_path);
            $r->update([
                'passport_path'       => '',
                'passport_number'     => '-',
                'passport_issued_on'  => '-',
                'passport_expires_on' => '-',
            ]);
            $count++;
        }
        $this->info("$count demande(s) effacée(s).");

        return self::SUCCESS;
    }
}
