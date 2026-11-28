<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A destination the user forwards their own SMS to. Credentials are the
     * user's own and are stored encrypted (see Channel model casts).
     */
    public function up(): void
    {
        Schema::create('channels', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('type');                 // 'email' | 'telegram' | 'webhook'
            $table->string('label')->nullable();
            $table->boolean('enabled')->default(true);
            // Encrypted JSON: SMTP host/port/user/pass/from/to, or telegram
            // bot token + chat id, or webhook url + secret.
            $table->text('config');
            $table->timestamps();

            $table->index(['user_id', 'type', 'enabled']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('channels');
    }
};
