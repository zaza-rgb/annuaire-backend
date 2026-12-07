
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Lot C : profil du commerçant (un par compte). Tous les champs sont facultatifs en base :
// le profil se remplit en plusieurs fois, et « complet » est calculé par le modèle.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('merchant_profiles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('phone', 20)->nullable();      // +55 puis 10 ou 11 chiffres, non vérifié par SMS
            $table->string('whatsapp', 20)->nullable();   // même format, facultatif
            $table->string('city', 100)->nullable();
            $table->string('seller_type', 20)->nullable(); // individual ou company
            $table->string('tax_id', 20)->nullable();      // CPF ou CNPJ, facultatif
            $table->text('description')->nullable();       // 1 000 caractères au maximum (validation)
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('merchant_profiles');
    }
};
