<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // Justificatifs : type (affiche, lieu, identité, partenaires, tarifs, prestations, autre)
    // et statut donné par l'administrateur (pending, verified, rejected).
    // Les justificatifs déjà envoyés deviennent « other » et « pending ».
    public function up(): void
    {
        Schema::table('event_documents', function (Blueprint $table) {
            $table->string('type', 20)->default('other')->after('event_id');
            $table->string('status', 10)->default('pending')->after('type');
            $table->text('status_reason')->nullable()->after('status');
            $table->foreignId('reviewed_by')->nullable()->after('status_reason')->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable()->after('reviewed_by');
            $table->index(['event_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::table('event_documents', function (Blueprint $table) {
            $table->dropIndex(['event_id', 'status']);
            $table->dropConstrainedForeignId('reviewed_by');
            $table->dropColumn(['type', 'status', 'status_reason', 'reviewed_at']);
        });
    }
};
