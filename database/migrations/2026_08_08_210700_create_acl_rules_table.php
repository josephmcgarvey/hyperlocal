<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('acl_rules', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('network_id')->constrained()->cascadeOnDelete();

            // Rules are evaluated in ascending position order. Traffic that
            // matches no rule is denied.
            $table->unsignedInteger('position')->default(0);
            $table->string('action')->default('deny');

            // Selector lists such as ["tag:ci", "group:eng", "device:<ulid>", "*"].
            $table->jsonb('sources');
            $table->jsonb('destinations');

            $table->string('protocol')->default('any');
            $table->jsonb('ports')->nullable();
            $table->boolean('enabled')->default(true);
            $table->string('comment')->nullable();
            $table->timestamps();

            $table->index(['network_id', 'position']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('acl_rules');
    }
};
