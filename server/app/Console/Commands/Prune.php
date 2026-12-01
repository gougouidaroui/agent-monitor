<?php

namespace App\Console\Commands;

use App\Services\MetricsRollup;
use Illuminate\Console\Command;

class Prune extends Command
{
    protected $signature = 'lanmon:prune';

    protected $description = 'Apply history retention (chunked deletes)';

    public function handle(MetricsRollup $rollup): int
    {
        $c = config('lanmon');
        $now = now();
        $r = [
            'raw samples' => $rollup->pruneTable('metric_samples', 'ts', $now->copy()->subDays($c['raw_retention_days'])),
            'hourly' => $rollup->pruneTable('metric_hourly', 'hour', $now->copy()->subDays($c['hourly_retention_days'])),
            'commands' => $rollup->pruneTable('agent_commands', 'created_at', $now->copy()->subDays($c['command_retention_days'])),
            'events' => $rollup->pruneTable('agent_events', 'created_at', $now->copy()->subDays($c['event_retention_days'])),
            'resolved alerts' => $rollup->pruneTable('alerts', 'resolved_at', $now->copy()->subDays($c['alert_retention_days'])),
        ];
        foreach ($r as $what => $n) {
            $this->line("pruned {$n} {$what}");
        }

        return self::SUCCESS;
    }
}
