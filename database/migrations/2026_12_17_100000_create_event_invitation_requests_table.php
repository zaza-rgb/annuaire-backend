<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('event_invitation_requests', function (Blueprint $t) {
            $t->id();
            $t->foreignId('event_id')->constrained()->cascadeOnDelete();
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->string('status', 20)->default('pending');
            $t->string('refusal_reason', 500)->nullable();
            $t->string('last_name', 80);
            $t->string('first_names', 120);
            $t->string('nationality', 2);
            $t->string('residence_country', 2);
            $t->string('residence_city', 100);
            $t->string('email');
            $t->string('phone', 20);
            $t->text('passport_number');
            $t->text('passport_issued_on');
            $t->text('passport_expires_on');
            $t->string('passport_path');
            $t->string('locale', 5)->nullable();
            $t->timestamp('consent_at');
            $t->timestamps();
            $t->unique(['event_id', 'email']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('event_invitation_requests');
    }
};
