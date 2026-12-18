<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Lot G : remboursements. Nouveau statut de commande : refunded (les autres : pending, paid, expired, to_refund).
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('event_orders', function (Blueprint $table) {
            $table->string('stripe_refund_id')->nullable()->after('stripe_session_id');
            $table->dateTime('refunded_at')->nullable()->after('paid_at');
            $table->string('refund_reason')->nullable()->after('refunded_at');
        });
    }

    public function down(): void
    {
        Schema::table('event_orders', function (Blueprint $table) {
            $table->dropColumn(['stripe_refund_id', 'refunded_at', 'refund_reason']);
        });
    }
};
