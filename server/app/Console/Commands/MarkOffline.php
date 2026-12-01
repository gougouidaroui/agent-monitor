<?php

namespace App\Console\Commands;

use App\Jobs\EvaluateAgentAlerts;
use App\Models\Agent;
use Illuminate\Console\Command;

class MarkOffline extends Command
{
    protected $signature = 'lanmon:mark-offline';

    protected $description = 'Mark agents offline after missed check-ins (server clock only)';

    public function handle(): int
    {
        $now = now();
        $candidates = Agent::where('status', 'online')
            ->whereNull('revoked_at')
            ->whereRaw('last_seen_at < DATE_SUB(?, INTERVAL GREATEST(current_interval * ?, ?) SECOND)',
                [$now, config('lanmon.offline_factor'), config('lanmon.offline_floor')])
            ->get();

        $n = 0;
        foreach ($candidates as $agent) {
            // Conditional update: if a check-in landed in between, last_seen_at changed and we skip it
            $updated = Agent::whereKey($agent->id)->where('status', 'online')
                ->where('last_seen_at', $agent->last_seen_at)
                ->update(['status' => 'offline', 'updated_at' => $now]);
            if ($updated) {
                $agent->logEvent('offline', ['last_seen_at' => $agent->last_seen_at->toIso8601ZuluString()]);
                EvaluateAgentAlerts::dispatch($agent->id);
                $n++;
            }
        }
        $this->info("marked {$n} agent(s) offline");

        return self::SUCCESS;
    }
}
