<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    // Type d'organisateur : « church_or_community » devient « institution » (cahier des charges v4).
    public function up(): void
    {
        DB::table('organizer_profiles')
            ->where('organizer_type', 'church_or_community')
            ->update(['organizer_type' => 'institution']);
    }

    public function down(): void
    {
        DB::table('organizer_profiles')
            ->where('organizer_type', 'institution')
            ->update(['organizer_type' => 'church_or_community']);
    }
};
