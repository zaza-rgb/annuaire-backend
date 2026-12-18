<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // Format de l'événement : présentiel, en ligne ou hybride (remplace is_online).
    // Données existantes : is_online = 1 devient « online », sinon « in_person ».
    public function up(): void
    {
        Schema::table('events', function (Blueprint $table) {
            $table->string('format', 10)->default('in_person')->after('address');
            $table->index('format');
        });

        DB::table('events')->where('is_online', true)->update(['format' => 'online']);

        Schema::table('events', function (Blueprint $table) {
            $table->dropColumn('is_online');
        });
    }

    // Retour arrière : « online » redevient is_online = 1 ; « hybrid » redevient présentiel (is_online = 0).
    public function down(): void
    {
        Schema::table('events', function (Blueprint $table) {
            $table->boolean('is_online')->default(false)->after('address');
        });

        DB::table('events')->where('format', 'online')->update(['is_online' => true]);

        Schema::table('events', function (Blueprint $table) {
            $table->dropIndex(['format']);
            $table->dropColumn('format');
        });
    }
};
