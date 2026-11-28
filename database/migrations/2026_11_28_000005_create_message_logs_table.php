<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One row per incoming SMS ingested from a device, plus the forwarding
     * outcome per channel. Lets a user see their own delivery history.
     */
    public function up(): void
    {
        Schema::create('message_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('device_id')->nullable()->constrained()->nullOnDelete();
            $table->string('sms_from')->nullable();
            $table->text('sms_body')->nullable();
            $table->timestamp('received_at')->nullable();
            $table->string('status')->default('pending'); // pending|forwarded|partial|failed|skipped
            $table->json('results')->nullable();          // per-channel outcome
            $table->timestamps();

            $table->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('message_logs');
    }
};
