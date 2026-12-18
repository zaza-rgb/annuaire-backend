<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Lot K, événement payant : la demande de lettre est rattachée à la commande du billet.
// Statuts : awaiting_payment (pas encore payée, invisible pour l'organisateur), pending, accepted, refused.
return new class extends Migration {
    public function up(): void
    {
        Schema::table('event_invitation_requests', function (Blueprint $t) {
            $t->unsignedBigInteger('order_id')->nullable()->after('user_id')->index();
        });
    }

    public function down(): void
    {
        Schema::table('event_invitation_requests', function (Blueprint $t) {
            $t->dropColumn('order_id');
        });
    }
};
