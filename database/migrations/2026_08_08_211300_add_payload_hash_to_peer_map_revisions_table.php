<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('peer_map_revisions', function (Blueprint $table) {
            // Digest of the meaningful part of the payload, excluding the
            // compilation timestamp. Lets a poll recognise that policy has not
            // changed and reuse the current revision instead of minting a new
            // one — otherwise every poll would look like a config change to the
            // agent.
            $table->char('payload_hash', 64)->nullable()->after('revision');

            $table->index(['network_id', 'payload_hash']);
        });
    }

    public function down(): void
    {
        Schema::table('peer_map_revisions', function (Blueprint $table) {
            $table->dropIndex(['network_id', 'payload_hash']);
            $table->dropColumn('payload_hash');
        });
    }
};
