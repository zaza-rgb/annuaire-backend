<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // Lot G, partie 1 : événement gratuit ou payant, billets (types, prix, quantité, période de vente).
    // Le paiement lui-même (Stripe, Pix) viendra ensuite.
    // « Règles d'accès » faisait doublon avec « Conditions d'accès » : le texte est fusionné dans access_conditions.
    public function up(): void
    {
        Schema::table('events', function (Blueprint $table) {
            $table->boolean('is_free')->default(true)->after('registration_required');
            $table->string('currency', 3)->default('BRL')->after('is_free');
        });

        Schema::create('event_ticket_types', function (Blueprint $table) {
            $table->id();
            $table->foreignId('event_id')->constrained()->cascadeOnDelete();
            $table->string('name', 100);
            $table->string('description', 500)->nullable();
            $table->unsignedInteger('price_cents');
            $table->unsignedInteger('quantity')->nullable(); // null = illimité
            $table->dateTime('sales_start')->nullable();
            $table->dateTime('sales_end')->nullable();
            $table->timestamps();
            $table->index('event_id');
        });

        DB::table('events')->whereNotNull('access_rules')->where('access_rules', '!=', '')->get(['id', 'access_conditions', 'access_rules'])
            ->each(function ($e) {
                $merged = trim(($e->access_conditions ? $e->access_conditions . "\n" : '') . $e->access_rules);
                DB::table('events')->where('id', $e->id)->update(['access_conditions' => mb_substr($merged, 0, 1000)]);
            });

        Schema::table('events', function (Blueprint $table) {
            $table->dropColumn('access_rules');
        });
    }

    public function down(): void
    {
        Schema::table('events', function (Blueprint $table) {
            $table->text('access_rules')->nullable()->after('accessibility_info');
        });
        Schema::dropIfExists('event_ticket_types');
        Schema::table('events', function (Blueprint $table) {
            $table->dropColumn(['is_free', 'currency']);
        });
    }
};
