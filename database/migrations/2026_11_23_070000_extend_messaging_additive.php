<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('conversation_participants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conversation_id')->constrained('conversations')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->timestamp('last_read_at')->nullable();
            $table->boolean('is_blocked')->default(false);
            $table->timestamps();

            $table->unique(['conversation_id', 'user_id']);
        });

        Schema::create('message_reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('message_id')->constrained('messages')->cascadeOnDelete();
            $table->foreignId('reporter_id')->constrained('users')->cascadeOnDelete();
            $table->string('reason', 100);
            $table->string('status', 20)->default('open');
            $table->timestamps();

            $table->unique(['message_id', 'reporter_id']);
        });

        Schema::table('conversations', function (Blueprint $table) {
            $table->string('type', 20)->default('business')->after('id');
        });

        Schema::table('messages', function (Blueprint $table) {
            $table->string('image_path')->nullable()->after('content');
        });

        // Reprise des conversations existantes : le client et le propriétaire du commerce deviennent participants.
        $now = now();
        DB::table('conversations')->whereNotNull('business_id')->orderBy('id')->get()->each(function ($conversation) use ($now) {
            $rows = [[
                'conversation_id' => $conversation->id,
                'user_id' => $conversation->user_id,
                'created_at' => $now,
                'updated_at' => $now,
            ]];

            $ownerId = DB::table('businesses')->where('id', $conversation->business_id)->value('owner_id');
            if ($ownerId) {
                $rows[] = [
                    'conversation_id' => $conversation->id,
                    'user_id' => $ownerId,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            DB::table('conversation_participants')->insertOrIgnore($rows);
        });
    }

    public function down(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->dropColumn('image_path');
        });

        Schema::table('conversations', function (Blueprint $table) {
            $table->dropColumn('type');
        });

        Schema::dropIfExists('message_reports');
        Schema::dropIfExists('conversation_participants');
    }
};
