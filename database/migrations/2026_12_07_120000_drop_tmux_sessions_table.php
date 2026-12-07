<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * tmux reporting was removed. The table held only what agents last reported,
 * which they report again on every poll, so nothing is lost by dropping it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('tmux_sessions');
    }

    public function down(): void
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

            $table->unique(['device_id', 'name']);
        });
    }
};
