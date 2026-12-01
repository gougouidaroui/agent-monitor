<?php

namespace App\Console\Commands;

use App\Models\Agent;
use App\Models\Alert;
use App\Models\AlertRule;
use App\Models\AlertState;
use App\Services\AlertEvaluator;
use Illuminate\Console\Command;

class AlertAdmin extends Command
{
    protected $signature = 'lanmon:alert
        {action : rules | add | enable | disable | delete | list | ack}
        {target? : rule id (for enable/disable/delete) or alert id (for ack)}
        {--name= : rule name (action=add)}
        {--metric= : metric name e.g. cpu, mem, disk.*, offline (action=add)}
        {--op=> : comparison operator >, >=, <, <= (action=add)}
        {--threshold= : firing threshold (action=add)}
        {--recover= : hysteresis recovery threshold (action=add)}
        {--for=0 : sustained breach duration in seconds (action=add)}
        {--cooldown=300 : cooldown between notifications in seconds (action=add)}
        {--repeat= : reminder interval in seconds while still firing (action=add)}
        {--severity=warning : info | warning | critical (action=add)}
        {--agent= : limit rule to one agent id/uuid/hostname (action=add)}
        {--all : include resolved alerts (action=list)}
        {--by=cli : acknowledger name (action=ack)}';

    protected $description = 'Manage alert rules and inspect or acknowledge alerts';

    public function handle(AlertEvaluator $evaluator): int
    {
        return match ($this->argument('action')) {
            'rules' => $this->listRules(),
            'add' => $this->addRule(),
            'enable' => $this->toggleRule(true),
            'disable' => $this->toggleRule(false, $evaluator),
            'delete' => $this->deleteRule(),
            'list' => $this->listAlerts(),
            'ack' => $this->ackAlert(),
            default => tap(self::FAILURE, fn () => $this->error('unknown action')),
        };
    }

    private function listRules(): int
    {
        $this->table(
            ['id', 'name', 'agent', 'condition', 'recover', 'for', 'cooldown', 'severity', 'enabled'],
            AlertRule::with('agent')->orderBy('id')->get()->map(fn (AlertRule $r) => [
                $r->id,
                $r->name,
                $r->agent?->hostname ?? '*',
                $r->metric === 'offline' ? 'offline' : "{$r->metric} {$r->operator} {$r->threshold}",
                $r->recover_threshold ?? '-',
                "{$r->for_seconds}s",
                "{$r->cooldown_seconds}s",
                $r->severity,
                $r->enabled ? 'yes' : 'no',
            ])
        );

        return self::SUCCESS;
    }

    private function addRule(): int
    {
        $metric = (string) $this->option('metric');
        $name = (string) ($this->option('name') ?: $metric);
        $op = (string) $this->option('op');
        $severity = (string) $this->option('severity');

        if ($metric === '') {
            $this->error('--metric is required');

            return self::FAILURE;
        }
        if ($metric !== 'offline' && $this->option('threshold') === null) {
            $this->error('--threshold is required for metric rules');

            return self::FAILURE;
        }
        if (! in_array($op, AlertRule::OPERATORS, true)) {
            $this->error('invalid --op; use one of: '.implode(', ', AlertRule::OPERATORS));

            return self::FAILURE;
        }
        if (! in_array($severity, AlertRule::SEVERITIES, true)) {
            $this->error('invalid --severity; use info, warning, or critical');

            return self::FAILURE;
        }

        $agentId = null;
        if ($key = $this->option('agent')) {
            $agent = Agent::where('id', ctype_digit((string) $key) ? (int) $key : 0)
                ->orWhere('uuid', $key)->orWhere('hostname', $key)->first();
            if (! $agent) {
                $this->error("agent not found: {$key}");

                return self::FAILURE;
            }
            $agentId = $agent->id;
        }

        $rule = AlertRule::create([
            'name' => $name,
            'agent_id' => $agentId,
            'metric' => $metric,
            'operator' => $op,
            'threshold' => $this->option('threshold') !== null ? (float) $this->option('threshold') : null,
            'recover_threshold' => $this->option('recover') !== null ? (float) $this->option('recover') : null,
            'for_seconds' => max(0, (int) $this->option('for')),
            'cooldown_seconds' => max(0, (int) $this->option('cooldown')),
            'repeat_seconds' => $this->option('repeat') !== null ? max(1, (int) $this->option('repeat')) : null,
            'severity' => $severity,
        ]);

        $this->info("created alert rule #{$rule->id} ({$rule->name})");

        return self::SUCCESS;
    }

    private function toggleRule(bool $enabled, ?AlertEvaluator $evaluator = null): int
    {
        $rule = AlertRule::find((int) $this->argument('target'));
        if (! $rule) {
            $this->error('rule not found');

            return self::FAILURE;
        }

        $rule->update(['enabled' => $enabled]);
        if (! $enabled && $evaluator) {
            $agentIds = AlertState::where('alert_rule_id', $rule->id)->where('state', 'firing')->pluck('agent_id')->unique();
            Agent::whereIn('id', $agentIds)->get()->each(fn (Agent $a) => $evaluator->evaluateAgent($a));
        }
        $this->info("rule #{$rule->id} ".($enabled ? 'enabled' : 'disabled'));

        return self::SUCCESS;
    }

    private function deleteRule(): int
    {
        $deleted = AlertRule::whereKey((int) $this->argument('target'))->delete();
        if (! $deleted) {
            $this->error('rule not found');

            return self::FAILURE;
        }
        $this->info('rule deleted');

        return self::SUCCESS;
    }

    private function listAlerts(): int
    {
        $q = Alert::with(['agent', 'rule'])->latest('id')->limit(50);
        if (! $this->option('all')) {
            $q->where('status', 'firing');
        }

        $this->table(
            ['id', 'status', 'severity', 'agent', 'rule', 'target', 'summary', 'fired', 'ack'],
            $q->get()->map(fn (Alert $a) => [
                $a->id,
                $a->status,
                $a->severity,
                $a->agent?->hostname ?? '-',
                $a->rule?->name ?? '-',
                $a->target ?: '-',
                $a->summary,
                $a->fired_at?->diffForHumans(),
                $a->acknowledged_at ? ($a->acknowledged_by ?? 'yes') : '-',
            ])
        );

        return self::SUCCESS;
    }

    private function ackAlert(): int
    {
        $alert = Alert::find((int) $this->argument('target'));
        if (! $alert || $alert->status !== 'firing') {
            $this->error('firing alert not found');

            return self::FAILURE;
        }

        $now = now();
        $by = (string) $this->option('by');
        $alert->update(['acknowledged_at' => $now, 'acknowledged_by' => $by]);
        AlertState::where('alert_rule_id', $alert->alert_rule_id)
            ->where('agent_id', $alert->agent_id)
            ->where('target', $alert->target)
            ->update(['acknowledged_at' => $now, 'acknowledged_by' => $by]);

        $this->info("acknowledged alert #{$alert->id}");

        return self::SUCCESS;
    }
}
