<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Only public keys are ever stored. Agents generate their WireGuard
        // private key locally and never transmit it.
        Schema::create('device_keys', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('device_id')->constrained()->cascadeOnDelete();
            $table->string('type')->default('wireguard');
            $table->string('public_key')->unique();
            $table->timestamp('expires_at')->nullable();
            $table->ulid('replaced_by_id')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();

            $table->index(['device_id', 'revoked_at']);
            $table->index('expires_at');
        });

        // Added separately: the self-referencing constraint cannot be declared
        // in the same statement that creates the primary key it points at.
        Schema::table('device_keys', function (Blueprint $table) {
            $table->foreign('replaced_by_id')->references('id')->on('device_keys')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('device_keys');
    }
};
