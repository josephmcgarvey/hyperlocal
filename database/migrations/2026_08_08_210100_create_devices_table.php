<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('devices', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('network_id')->constrained()->cascadeOnDelete();
            $table->foreignId('owner_id')->nullable()->constrained('users')->nullOnDelete();

            $table->string('hostname');
            $table->string('display_name')->nullable();
            $table->string('os')->nullable();
            $table->string('os_version')->nullable();
            $table->string('arch')->nullable();
            $table->string('agent_version')->nullable();
            $table->string('ssh_user')->nullable();

            $table->string('status')->default('pending');

            $table->ipAddress('ipv4_address');
            $table->ipAddress('ipv6_address')->nullable();

            $table->timestamp('enrolled_at')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();

            // The allocator serialises address assignment, but these are what
            // make a collision impossible even if the allocator is wrong.
            // PostgreSQL treats NULLs as distinct, so many devices may have no
            // IPv6 address.
            $table->unique(['network_id', 'ipv4_address']);
            $table->unique(['network_id', 'ipv6_address']);

            $table->index(['network_id', 'status']);
            $table->index('last_seen_at');
        });

        // Guards against an IPv6 address landing in the IPv4 column. Pool
        // containment is enforced in the allocator, which knows the network.
        DB::statement('ALTER TABLE devices ADD CONSTRAINT devices_ipv4_address_family_check CHECK (family(ipv4_address) = 4)');
        DB::statement('ALTER TABLE devices ADD CONSTRAINT devices_ipv6_address_family_check CHECK (ipv6_address IS NULL OR family(ipv6_address) = 6)');
    }

    public function down(): void
    {
        Schema::dropIfExists('devices');
    }
};
