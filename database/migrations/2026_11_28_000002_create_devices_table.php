<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A phone registered by a user. A device belongs to exactly one user and
     * can only ever pull that user's own config.
     */
    public function up(): void
    {
        Schema::create('devices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name')->nullable();          // user-set label, e.g. "Pixel 8"
            $table->string('platform')->default('android');
            $table->string('app_version')->nullable();
            $table->boolean('forwarding_enabled')->default(true);
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'forwarding_enabled']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('devices');
    }
};
