<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // Historique de la modération : décisions et consultation des justificatifs.
    // events.status est une chaîne de 20 caractères : « complement_requested » tient tout juste.
    public function up(): void
    {
        Schema::create('event_moderation_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('event_id')->constrained('events')->cascadeOnDelete();
            $table->foreignId('admin_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('action', 30);
            $table->string('from_status', 20)->nullable();
            $table->string('to_status', 20)->nullable();
            $table->text('reason')->nullable();
            // Pas de clé étrangère : la trace reste si le justificatif est supprimé
            $table->unsignedBigInteger('document_id')->nullable();
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('event_moderation_logs');
    }
};
