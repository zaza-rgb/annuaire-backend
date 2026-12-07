<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('events', function (Blueprint $table) {
            $table->boolean('is_online')->default(false)->after('address');
            $table->string('online_url', 500)->nullable()->after('is_online');
            $table->string('country_code', 2)->default('BR')->after('online_url');
            $table->boolean('registration_required')->default(true)->after('capacity');
            $table->string('contact_email', 150)->nullable()->after('registration_required');
            $table->string('contact_phone', 20)->nullable()->after('contact_email');
            $table->string('contact_whatsapp', 20)->nullable()->after('contact_phone');
            $table->text('moderation_reason')->nullable()->after('status');
            $table->text('admin_message')->nullable()->after('moderation_reason');
        });
    }

    public function down(): void
    {
        Schema::table('events', function (Blueprint $table) {
            $table->dropColumn([
                'is_online',
                'online_url',
                'country_code',
                'registration_required',
                'contact_email',
                'contact_phone',
                'contact_whatsapp',
                'moderation_reason',
                'admin_message',
            ]);
        });
    }
};