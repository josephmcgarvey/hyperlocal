<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tmux_sessions', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('device_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->unsignedInteger('windows')->default(0);
            $table->boolean('attached')->default(false);
            $table->string('working_directory')->nullable();
            $table->timestamp('last_activity_at')->nullable();
            $table->timestamp('observed_at');
            $table->timestamps();

            // Session names are unique per device, which makes reporting an
            // upsert rather than an append.
            $table->unique(['device_id', 'name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tmux_sessions');
    }
};
