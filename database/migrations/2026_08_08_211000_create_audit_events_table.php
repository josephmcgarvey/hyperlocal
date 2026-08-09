<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Append-only. There is deliberately no updated_at column and no policy
        // permitting updates or deletes.
        Schema::create('audit_events', function (Blueprint $table) {
            $table->ulid('id')->primary();

            // Actors are users (bigint keys) or devices (ULID keys), so these
            // are varchar columns wide enough for either.
            $table->string('actor_type')->nullable();
            $table->string('actor_id', 26)->nullable();

            // Retained separately so the trail stays readable after the actor
            // record is deleted.
            $table->string('actor_label')->nullable();

            $table->string('action');

            $table->string('subject_type')->nullable();
            $table->string('subject_id', 26)->nullable();
            $table->string('subject_label')->nullable();

            $table->jsonb('changes')->nullable();
            $table->jsonb('context')->nullable();
            $table->timestamp('created_at');

            $table->index('action');
            $table->index('created_at');
            $table->index(['subject_type', 'subject_id']);
            $table->index(['actor_type', 'actor_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_events');
    }
};
