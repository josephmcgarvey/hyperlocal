<?php

namespace App\Console\Commands;

use App\Models\AuditEvent;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

class PruneAuditEvents extends Command
{
    protected $signature = 'hyperlocal:prune-audit-events
                            {--days=365 : Retain events newer than this}
                            {--chunk=1000 : Rows to delete per statement}';

    protected $description = 'Trim the audit trail to the retention window';

    public function handle(): int
    {
        $days = max(1, (int) $this->option('days'));
        $chunk = max(1, (int) $this->option('chunk'));
        $cutoff = Carbon::now()->subDays($days);

        $total = 0;

        // Deleted in batches so a long-neglected instance does not lock the
        // table while removing a year of rows in one statement.
        do {
            $deleted = AuditEvent::where('created_at', '<', $cutoff)->limit($chunk)->delete();
            $total += $deleted;
        } while ($deleted > 0);

        $this->info("Pruned {$total} audit events older than {$days} days.");

        return self::SUCCESS;
    }
}
