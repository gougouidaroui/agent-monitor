<?php

namespace App\Console\Commands;

use App\Models\Agent;
use App\Services\AlertEvaluator;
use Illuminate\Console\Command;

class EvaluateAlerts extends Command
{
    protected $signature = 'lanmon:evaluate-alerts {--agent= : evaluate a single agent id, uuid, or hostname}';

    protected $description = 'Evaluate alert rules across active agents';

    public function handle(AlertEvaluator $evaluator): int
    {
        $query = Agent::whereNull('revoked_at');
        if ($key = $this->option('agent')) {
            $query->where(fn ($q) => $q
                ->where('id', ctype_digit((string) $key) ? (int) $key : 0)
                ->orWhere('uuid', $key)
                ->orWhere('hostname', $key));
        }

        $count = 0;
        $query->orderBy('id')->chunkById(100, function ($agents) use ($evaluator, &$count) {
            foreach ($agents as $agent) {
                $evaluator->evaluateAgent($agent);
                $count++;
            }
        });

        $this->info("evaluated alerts for {$count} agent(s)");

        return self::SUCCESS;
    }
}
