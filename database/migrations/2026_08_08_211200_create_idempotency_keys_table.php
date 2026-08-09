<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Lets an agent safely retry a request whose response it never saw,
        // without consuming a second use of a one-time enrollment token.
        Schema::create('idempotency_keys', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('key');
            $table->string('endpoint');
            $table->unsignedSmallInteger('response_status');

            // `json` rather than `jsonb`: jsonb normalises key order, so a
            // replayed response would differ from the original body it is
            // meant to reproduce exactly.
            $table->json('response_body');
            $table->timestamp('created_at');

            $table->unique(['endpoint', 'key']);
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('idempotency_keys');
    }
};
