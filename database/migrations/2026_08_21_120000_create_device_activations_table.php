<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A device-code activation, in the shape of RFC 8628.
     *
     * It exists so a machine can join without anyone copying a secret onto it.
     * The agent holds a long secret it generated the request with; the operator
     * types a short code into the panel. Neither is the other, which is what
     * lets the short one be short.
     */
    public function up(): void
    {
        Schema::create('device_activations', function (Blueprint $table) {
            $table->ulid('id')->primary();

            // Hashed exactly like an enrollment token: the agent keeps the
            // plaintext, the server keeps only enough to recognise it.
            $table->char('device_code_hash', 64)->unique();

            // Typed by a person, so it is short and drawn from an alphabet with
            // no characters that look alike. Unique among live activations
            // rather than for all time — see the partial index below.
            $table->string('user_code', 16);

            // What the machine says about itself, shown to the operator before
            // they approve. Claims, not facts: an activation request is
            // unauthenticated, which is the whole point.
            $table->string('hostname')->nullable();
            $table->string('os')->nullable();
            $table->string('arch')->nullable();
            $table->string('agent_version')->nullable();
            $table->string('ssh_user')->nullable();

            // Sent when the activation is requested, not when it is approved:
            // the agent generates its key pair up front and only ever transmits
            // the public half, exactly as enrollment does.
            $table->text('public_key');
            $table->ipAddress('requested_from')->nullable();

            $table->string('status')->default('pending');

            // Chosen by the operator at approval, not asked for by the machine.
            // A device still cannot place itself into a policy group.
            $table->foreignUlid('network_id')->nullable()->constrained()->nullOnDelete();
            $table->jsonb('tags')->nullable();

            $table->foreignUlid('device_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('approved_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();

            // Set when the agent collects its credential. A device code is
            // good for exactly one, so this is what makes a second poll
            // useless rather than a way to mint more.
            $table->timestamp('credential_issued_at')->nullable();

            $table->timestamp('expires_at');
            $table->timestamp('last_polled_at')->nullable();
            $table->timestamps();

            $table->index('status');
            $table->index('expires_at');
        });

        // Two live activations must never share a user code, or approving one
        // would be ambiguous. Finished rows are excluded so a code becomes
        // available again rather than being burnt for ever. Postgres enforces
        // this; nothing relies on the application checking first.
        DB::statement(
            "CREATE UNIQUE INDEX device_activations_live_user_code_unique
             ON device_activations (user_code)
             WHERE status = 'pending'"
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('device_activations');
    }
};
