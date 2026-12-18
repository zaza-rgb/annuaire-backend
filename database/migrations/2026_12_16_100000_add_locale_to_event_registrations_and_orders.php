<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Langue de l'interface au moment de l'inscription ou de l'achat (fr, en ou pt) : les e-mails partent dans cette langue.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('event_registrations', function (Blueprint $table) {
            $table->string('locale', 2)->nullable();
        });
        Schema::table('event_orders', function (Blueprint $table) {
            $table->string('locale', 2)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('event_registrations', function (Blueprint $table) {
            $table->dropColumn('locale');
        });
        Schema::table('event_orders', function (Blueprint $table) {
            $table->dropColumn('locale');
        });
    }
};
