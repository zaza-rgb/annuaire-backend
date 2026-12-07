<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // Garde-fou : la ligne 27 manque dans la table « migrations ». Les colonnes de réponse du
    // commerçant existent dans la base ; cette migration ne les crée que si elles manquent.
    public function up(): void
    {
        Schema::table('reviews', function (Blueprint $table) {
            if (! Schema::hasColumn('reviews', 'merchant_reply')) {
                $table->text('merchant_reply')->nullable();
            }
            if (! Schema::hasColumn('reviews', 'replied_at')) {
                $table->dateTime('replied_at')->nullable();
            }
        });
    }

    public function down(): void
    {
        // Rien à défaire : ces colonnes appartiennent à la migration d'origine.
    }
};
