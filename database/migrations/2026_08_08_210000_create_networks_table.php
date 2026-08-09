<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('networks', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('name');
            $table->string('slug')->unique();

            // ipv4_cidr and ipv6_cidr are added below: Laravel's schema builder
            // has no helper for PostgreSQL's native `cidr` type.

            $table->jsonb('dns_settings')->nullable();
            $table->jsonb('relay_settings')->nullable();
            $table->unsignedSmallInteger('key_rotation_days')->default(180);
            $table->boolean('auto_approve_devices')->default(false);
            $table->timestamps();
        });

        // `cidr` rejects host bits being set, so the database itself guarantees
        // a pool is stored as a true network address.
        DB::statement('ALTER TABLE networks ADD COLUMN ipv4_cidr cidr NOT NULL');
        DB::statement('ALTER TABLE networks ADD COLUMN ipv6_cidr cidr NULL');

        // family() returns 4 or 6; this stops an IPv6 block being stored in the
        // IPv4 pool column and vice versa.
        DB::statement('ALTER TABLE networks ADD CONSTRAINT networks_ipv4_cidr_family_check CHECK (family(ipv4_cidr) = 4)');
        DB::statement('ALTER TABLE networks ADD CONSTRAINT networks_ipv6_cidr_family_check CHECK (ipv6_cidr IS NULL OR family(ipv6_cidr) = 6)');
    }

    public function down(): void
    {
        Schema::dropIfExists('networks');
    }
};
