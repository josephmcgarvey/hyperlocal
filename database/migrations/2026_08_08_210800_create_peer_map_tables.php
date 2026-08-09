<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Immutable compiled network configuration. Phase 2 issues default-deny
        // revisions; Phase 3 compiles ACL policy into real peer sets.
        Schema::create('peer_map_revisions', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('network_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('revision');
            $table->jsonb('payload');
            $table->timestamp('created_at')->nullable();

            $table->unique(['network_id', 'revision']);
        });

        Schema::create('device_peer_map_acks', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('device_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('peer_map_revision_id')
                ->constrained('peer_map_revisions')->cascadeOnDelete();
            $table->string('status')->default('applied');
            $table->text('error')->nullable();
            $table->timestamp('applied_at')->nullable();
            $table->timestamps();

            $table->unique(['device_id', 'peer_map_revision_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('device_peer_map_acks');
        Schema::dropIfExists('peer_map_revisions');
    }
};
