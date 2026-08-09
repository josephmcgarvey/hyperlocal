<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('device_endpoints', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('device_id')->constrained()->cascadeOnDelete();
            $table->ipAddress('address');
            $table->unsignedInteger('port');
            $table->string('type')->default('local');
            $table->unsignedSmallInteger('priority')->default(0);
            $table->timestamp('observed_at');
            $table->timestamps();

            $table->unique(['device_id', 'address', 'port']);
            $table->index(['device_id', 'priority']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('device_endpoints');
    }
};
