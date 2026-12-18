<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Lot J : formulaire de renseignements du participant.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('event_registrations', function (Blueprint $table) {
            $table->string('last_name', 80)->nullable();
            $table->string('first_names', 120)->nullable();
            $table->string('nationality', 2)->nullable();
            $table->string('residence_country', 2)->nullable();
            $table->string('residence_city', 100)->nullable();
            // Nom complet (nom + prénoms) : la colonne existe déjà, on l'agrandit
            $table->string('full_name', 210)->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('event_registrations', function (Blueprint $table) {
            $table->dropColumn(['last_name', 'first_names', 'nationality', 'residence_country', 'residence_city']);
        });
    }
};
