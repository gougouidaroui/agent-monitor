<?php

namespace App\Http\Controllers\Api\Ui;

use App\Http\Controllers\Controller;
use App\Models\Agent;
use App\Models\Alert;
use App\Models\AlertRule;
use App\Models\AlertState;
use App\Services\AlertEvaluator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AlertsUiController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $status = $request->query('status');
        $alerts = Alert::with(['agent:id,hostname,ip,status', 'rule:id,name,metric'])
            ->when(in_array($status, ['firing', 'resolved'], true), fn ($q) => $q->where('status', $status))
            ->latest('id')
            ->limit(100)
            ->get();

        $rules = AlertRule::with('agent:id,hostname')->orderBy('id')->get();

        return response()->json([
            'alerts' => $alerts,
            'rules' => $rules,
        ]);
    }

    public function ack(Alert $alert): JsonResponse
    {
        if ($alert->status !== 'firing') {
            return response()->json(['message' => 'alert is already resolved'], 422);
        }

        $now = now();
        $alert->update(['acknowledged_at' => $now, 'acknowledged_by' => 'operator']);
        AlertState::where('alert_rule_id', $alert->alert_rule_id)
            ->where('agent_id', $alert->agent_id)
            ->where('target', $alert->target)
            ->update(['acknowledged_at' => $now, 'acknowledged_by' => 'operator']);

        return response()->json(['alert' => $alert->fresh(['agent:id,hostname,ip,status', 'rule:id,name,metric'])]);
    }

    public function storeRule(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'agent_id' => ['nullable', 'integer', 'exists:agents,id'],
            'metric' => ['required', 'string', 'max:64'],
            'operator' => ['required', 'in:>,>=,<,<='],
            'threshold' => ['nullable', 'numeric', 'required_unless:metric,offline'],
            'recover_threshold' => ['nullable', 'numeric'],
            'for_seconds' => ['integer', 'min:0', 'max:86400'],
            'cooldown_seconds' => ['integer', 'min:0', 'max:86400'],
            'repeat_seconds' => ['nullable', 'integer', 'min:60', 'max:86400'],
            'severity' => ['required', 'in:info,warning,critical'],
            'notify_on_resolve' => ['boolean'],
        ]);

        $rule = AlertRule::create([
            'name' => $data['name'],
            'agent_id' => $data['agent_id'] ?? null,
            'metric' => $data['metric'],
            'operator' => $data['operator'],
            'threshold' => $data['metric'] === 'offline' ? null : (float) $data['threshold'],
            'recover_threshold' => isset($data['recover_threshold']) ? (float) $data['recover_threshold'] : null,
            'for_seconds' => (int) ($data['for_seconds'] ?? 0),
            'cooldown_seconds' => (int) ($data['cooldown_seconds'] ?? config('lanmon.alert_default_cooldown', 300)),
            'repeat_seconds' => isset($data['repeat_seconds']) ? (int) $data['repeat_seconds'] : null,
            'severity' => $data['severity'],
            'notify_on_resolve' => (bool) ($data['notify_on_resolve'] ?? true),
            'enabled' => true,
        ]);

        return response()->json(['rule' => $rule->load('agent:id,hostname')], 201);
    }

    public function updateRule(Request $request, AlertRule $rule, AlertEvaluator $evaluator): JsonResponse
    {
        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
        ]);

        $rule->update(['enabled' => $data['enabled']]);
        if (! $data['enabled']) {
            $agentIds = AlertState::where('alert_rule_id', $rule->id)->where('state', 'firing')->pluck('agent_id')->unique();
            Agent::whereIn('id', $agentIds)->get()->each(fn (Agent $a) => $evaluator->evaluateAgent($a));
        }

        return response()->json(['rule' => $rule->fresh('agent:id,hostname')]);
    }

    public function destroyRule(AlertRule $rule): JsonResponse
    {
        $rule->delete();

        return response()->json(['deleted' => true]);
    }
}
