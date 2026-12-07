<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // Places illimitées : capacity reste vide (null) et ce drapeau dit que c'est voulu.
    // Sans lui, on ne distingue pas « illimitées » de « pas encore rempli » (brouillon).
    public function up(): void
    {
        Schema::table('events', function (Blueprint $table) {
            $table->boolean('unlimited_capacity')->default(false)->after('capacity');
        });
    }

    public function down(): void
    {
        Schema::table('events', function (Blueprint $table) {
            $table->dropColumn('unlimited_capacity');
        });
    }
};
