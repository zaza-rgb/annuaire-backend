<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Supprime la table de la vérification par SMS (abandonnée le 05/12/2026,
     * remplacée par le code par e-mail et Google Authenticator).
     */
    public function up(): void
    {
        Schema::dropIfExists('phone_verifications');
    }

    /**
     * Pas de retour en arrière : la fonctionnalité SMS n'existe plus.
     */
    public function down(): void
    {
        //
    }
};
