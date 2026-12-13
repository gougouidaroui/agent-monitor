<?php

namespace App\Jobs;

use App\Models\Agent;
use App\Services\AlertEvaluator;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class EvaluateAgentAlerts implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $uniqueFor = 120;

    public function __construct(public int $agentId) {}

    public function uniqueId(): string
    {
        return (string) $this->agentId;
    }

    public function handle(AlertEvaluator $evaluator): void
    {
        $agent = Agent::find($this->agentId);
        if ($agent) {
            $evaluator->evaluateAgent($agent);
        }
    }
}
