<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Record how far a device's clock is from the control plane's.
     *
     * Liveness used to be taken from the timestamp the device put in its own
     * heartbeat, and a heartbeat older than the one already stored was
     * rejected. A device whose clock ran behind — a machine holding local time
     * in a hardware clock the OS reads as UTC, for instance — therefore had
     * every heartbeat refused for ever, and showed as offline while its tunnel
     * carried traffic perfectly well. The only trace was a line in its own log.
     *
     * Liveness now comes from the server's clock, and the difference is kept
     * here so a wrong clock is something an operator can see and fix rather
     * than a device that silently appears dead.
     */
    public function up(): void
    {
        Schema::table('devices', function (Blueprint $table) {
            $table->integer('clock_skew_seconds')->nullable()->after('last_seen_at');
        });
    }

    public function down(): void
    {
        Schema::table('devices', function (Blueprint $table) {
            $table->dropColumn('clock_skew_seconds');
        });
    }
};
