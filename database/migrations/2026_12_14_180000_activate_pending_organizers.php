<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Les comptes organisateur ne passent plus par une validation de l'administrateur.
return new class extends Migration
{
    public function up(): void
    {
        DB::table('users')->where('role', 'organizer')->where('status', 'pending')->update(['status' => 'active']);
    }

    public function down(): void
    {
        // Rien : on ne sait plus quels comptes étaient en attente.
    }
};
