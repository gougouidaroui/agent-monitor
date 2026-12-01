<?php

namespace App\Jobs;

use App\Models\Agent;
use App\Services\AlertEvaluator;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class EvaluateAgentAlerts implements ShouldQueue
{
    use Queueable;

    public function __construct(public int $agentId) {}

    public function handle(AlertEvaluator $evaluator): void
    {
        $agent = Agent::find($this->agentId);
        if ($agent) {
            $evaluator->evaluateAgent($agent);
        }
    }
}
