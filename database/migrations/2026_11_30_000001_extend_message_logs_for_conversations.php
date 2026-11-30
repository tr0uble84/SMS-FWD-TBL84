<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Turn message_logs into a two-way conversation store.
     *  - direction: 'in' (received, existing rows) or 'out' (sent from portal)
     *  - peer:      the other party's number (groups a conversation)
     *  - sms_to:    destination for outbound
     *  - read_at:   when the user read an inbound message in the portal
     * Outbound rows reuse `status`: queued | sending | sent | failed.
     */
    public function up(): void
    {
        Schema::table('message_logs', function (Blueprint $table) {
            $table->string('direction', 4)->default('in')->after('device_id');
            $table->string('peer')->nullable()->after('direction');
            $table->string('sms_to')->nullable()->after('sms_from');
            $table->timestamp('read_at')->nullable()->after('results');
            $table->index(['user_id', 'peer', 'id']);
        });

        // Existing rows are all inbound; their conversation key is the sender.
        DB::table('message_logs')->whereNull('peer')->update([
            'peer' => DB::raw('sms_from'),
            'direction' => 'in',
        ]);
    }

    public function down(): void
    {
        Schema::table('message_logs', function (Blueprint $table) {
            $table->dropIndex(['user_id', 'peer', 'id']);
            $table->dropColumn(['direction', 'peer', 'sms_to', 'read_at']);
        });
    }
};
