<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('enrollment_tokens', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('network_id')->constrained()->cascadeOnDelete();
            $table->foreignId('created_by_id')->nullable()->constrained('users')->nullOnDelete();

            // Only the SHA-256 hash is stored. The plaintext is shown to the
            // operator once at creation and is not recoverable afterwards.
            $table->char('token_hash', 64)->unique();

            // A short non-secret fragment so an operator can tell tokens apart
            // in the UI without the plaintext being retrievable.
            $table->string('prefix', 8);

            $table->string('description')->nullable();
            $table->boolean('reusable')->default(false);
            $table->unsignedInteger('max_uses')->nullable();
            $table->unsignedInteger('uses')->default(0);
            $table->jsonb('tags')->nullable();
            $table->timestamp('expires_at');
            $table->timestamp('consumed_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();

            $table->index(['network_id', 'expires_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('enrollment_tokens');
    }
};
