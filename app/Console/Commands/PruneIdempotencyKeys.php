<?php

namespace App\Console\Commands;

use App\Models\IdempotencyKey;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

class PruneIdempotencyKeys extends Command
{
    protected $signature = 'hyperlocal:prune-idempotency-keys {--hours=48 : Retain keys newer than this}';

    protected $description = 'Remove stored responses for requests old enough that no agent will retry them';

    public function handle(): int
    {
        $hours = max(1, (int) $this->option('hours'));
        $cutoff = Carbon::now()->subHours($hours);

        // These hold whole response bodies, including the credential handed out
        // by an enrollment claim, so they are not kept a moment longer than a
        // plausible retry window.
        $deleted = IdempotencyKey::where('created_at', '<', $cutoff)->delete();

        $this->info("Pruned {$deleted} idempotency keys older than {$hours}h.");

        return self::SUCCESS;
    }
}
