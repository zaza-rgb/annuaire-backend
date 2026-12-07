<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Profil de l'organisateur (lot B). Les colonnes sont facultatives en base : un organisateur
// « pending » peut préparer son profil par morceaux ; la complétude est calculée par le modèle.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('organizer_profiles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('organization_name', 120)->nullable();
            $table->string('organizer_type', 30)->nullable();
            $table->string('phone', 20)->nullable();      // +55…, non vérifié par SMS
            $table->string('whatsapp', 20)->nullable();   // +55…, facultatif
            $table->string('city', 100)->nullable();
            $table->text('description')->nullable();
            $table->string('logo_path')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('organizer_profiles');
    }
};
