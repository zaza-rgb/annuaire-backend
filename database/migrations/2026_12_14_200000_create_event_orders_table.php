<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Lot G : commandes de billets payés par Stripe. La commande garde les renseignements du participant
// jusqu'au paiement ; l'inscription (et le code d'entrée) n'est créée qu'une fois le paiement vérifié.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('event_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('event_id')->constrained()->cascadeOnDelete();
            $table->foreignId('ticket_type_id')->nullable()->constrained('event_ticket_types')->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('registration_id')->nullable()->constrained('event_registrations')->nullOnDelete();
            $table->string('ticket_name', 100);
            $table->unsignedInteger('amount_cents');
            $table->string('currency', 3);
            $table->string('email');
            $table->json('participant');
            // pending, paid, expired, to_refund
            $table->string('status', 20)->default('pending');
            $table->string('stripe_session_id')->nullable()->unique();
            $table->dateTime('expires_at');
            $table->dateTime('paid_at')->nullable();
            $table->timestamps();
            $table->index(['event_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('event_orders');
    }
};
