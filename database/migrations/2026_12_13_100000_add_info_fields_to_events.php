<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // Lot I (cahier des charges v5, section 3) : informations affichées sur la page d'un événement.
    // Tous les champs sont facultatifs. Les tarifs et les billets viendront avec le lot G.
    public function up(): void
    {
        Schema::table('events', function (Blueprint $table) {
            $table->string('official_website', 500)->nullable()->after('description');
            $table->string('target_audience', 255)->nullable()->after('capacity');
            $table->text('access_conditions')->nullable()->after('target_audience');
            $table->unsignedTinyInteger('min_age')->nullable()->after('access_conditions');
            $table->dateTime('registration_deadline')->nullable()->after('min_age');
            $table->text('program')->nullable()->after('registration_deadline');
            $table->text('transport_info')->nullable()->after('program');
            $table->text('accommodation_info')->nullable()->after('transport_info');
            $table->text('catering_info')->nullable()->after('accommodation_info');
            $table->text('accessibility_info')->nullable()->after('catering_info');
            $table->text('access_rules')->nullable()->after('accessibility_info');
            $table->text('refund_policy')->nullable()->after('access_rules');
        });
    }

    public function down(): void
    {
        Schema::table('events', function (Blueprint $table) {
            $table->dropColumn([
                'official_website', 'target_audience', 'access_conditions', 'min_age',
                'registration_deadline', 'program', 'transport_info', 'accommodation_info',
                'catering_info', 'accessibility_info', 'access_rules', 'refund_policy',
            ]);
        });
    }
};
