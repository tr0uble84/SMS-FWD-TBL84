<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A matching rule that decides which incoming SMS get forwarded and to
     * which of the user's channels.
     */
    public function up(): void
    {
        Schema::create('rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name')->nullable();
            $table->boolean('enabled')->default(true);
            // Match against the SMS sender and/or body. Null = match anything.
            $table->string('match_sender')->nullable();   // substring or regex (see match_type)
            $table->string('match_body')->nullable();
            $table->string('match_type')->default('contains'); // 'contains' | 'regex' | 'exact'
            $table->unsignedInteger('priority')->default(100);
            $table->timestamps();

            $table->index(['user_id', 'enabled']);
        });

        // Which channels a rule fans out to (both owned by the same user).
        Schema::create('rule_channel', function (Blueprint $table) {
            $table->id();
            $table->foreignId('rule_id')->constrained()->cascadeOnDelete();
            $table->foreignId('channel_id')->constrained()->cascadeOnDelete();
            $table->unique(['rule_id', 'channel_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rule_channel');
        Schema::dropIfExists('rules');
    }
};
