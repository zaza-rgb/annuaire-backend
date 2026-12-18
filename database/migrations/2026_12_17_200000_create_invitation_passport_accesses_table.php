<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('invitation_passport_accesses', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('invitation_request_id')->index();
            $t->unsignedBigInteger('user_id');
            $t->string('action', 20);
            $t->timestamp('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('invitation_passport_accesses');
    }
};
