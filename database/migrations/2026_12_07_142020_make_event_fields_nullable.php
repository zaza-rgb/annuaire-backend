<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('events', function (Blueprint $table) {
            $table->string('city', 100)->nullable()->change();
            $table->string('address', 255)->nullable()->change();
            $table->unsignedInteger('capacity')->nullable()->change();
            $table->dateTime('starts_at')->nullable()->change();
            $table->dateTime('ends_at')->nullable()->change();
            $table->unsignedBigInteger('event_category_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('events', function (Blueprint $table) {
            $table->string('city', 100)->nullable(false)->change();
            $table->string('address', 255)->nullable(false)->change();
            $table->unsignedInteger('capacity')->nullable(false)->change();
            $table->dateTime('starts_at')->nullable(false)->change();
            $table->dateTime('ends_at')->nullable(false)->change();
            $table->unsignedBigInteger('event_category_id')->nullable(false)->change();
        });
    }
};