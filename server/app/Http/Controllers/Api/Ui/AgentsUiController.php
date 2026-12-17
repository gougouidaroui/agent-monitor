<?php

namespace App\Http\Controllers\Api\Ui;

use App\Http\Controllers\Controller;
use App\Models\Agent;
use App\Models\AgentCommand;
use App\Models\Alert;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class AgentsUiController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $q = Agent::query()->whereNull('revoked_at')->orderBy('hostname');

        if ($status = $request->query('status')) {
            if (in_array($status, ['online', 'offline'], true)) {
                $q->where('status', $status);
            }
        }
        if ($search = trim((string) $request->query('q', ''))) {
            $q->where(fn ($sub) => $sub
                ->where('hostname', 'like', "%{$search}%")
                ->orWhere('ip', 'like', "%{$search}%")
                ->orWhere('os', 'like', "%{$search}%"));
        }

        $rows = $q->withCount(['alerts as firing_alerts_count' => fn ($a) => $a->where('status', 'firing')])
            ->with(['certificates' => fn ($c) => $c->whereNull('revoked_at')->latest('expires_at')->limit(1)])
            ->get();

        $watchKeys = $rows->map(fn (Agent $a) => Agent::watchCacheKey($a->id))->all();
        $watched = $watchKeys ? Cache::many($watchKeys) : [];

        $agents = $rows->map(fn (Agent $a) => [
                'id' => $a->id,
                'uuid' => $a->uuid,
                'hostname' => $a->hostname,
                'os' => $a->os,
                'os_version' => $a->os_version,
                'arch' => $a->arch,
                'agent_version' => $a->agent_version,
                'ip' => $a->ip,
                'status' => $a->status,
                'current_interval' => $a->current_interval,
                'backlog' => $a->backlog,
                'clock_skew_s' => $a->clock_skew_s,
                'last_metrics' => $a->last_metrics,
                'last_metrics_at' => $a->last_metrics_at?->toIso8601ZuluString(),
                'last_seen_at' => $a->last_seen_at?->toIso8601ZuluString(),
                'firing_alerts_count' => $a->firing_alerts_count,
                'watched' => ! empty($watched[Agent::watchCacheKey($a->id)]),
                'cert_expires_at' => $a->certificates->first()?->expires_at?->toIso8601ZuluString(),
            ]);

        $agentCounts = Agent::whereNull('revoked_at')
            ->selectRaw('status, COUNT(*) as n')
            ->groupBy('status')
            ->pluck('n', 'status');

        $alertCounts = Alert::where('status', 'firing')
            ->selectRaw('severity, COUNT(*) as n')
            ->groupBy('severity')
            ->pluck('n', 'severity');

        $counts = [
            'total' => (int) $agentCounts->sum(),
            'online' => (int) ($agentCounts['online'] ?? 0),
            'offline' => (int) ($agentCounts['offline'] ?? 0),
            'firing_alerts' => (int) $alertCounts->sum(),
            'critical_alerts' => (int) ($alertCounts['critical'] ?? 0),
        ];

        return response()->json([
            'summary' => $counts,
            'agents' => $agents,
            'command_types' => config('lanmon.command_types'),
        ]);
    }

    public function show(Agent $agent): JsonResponse
    {
        $agent->load([
            'certificates' => fn ($c) => $c->whereNull('revoked_at')->latest('expires_at')->limit(1),
        ]);

        return response()->json([
            'agent' => [
                'id' => $agent->id,
                'uuid' => $agent->uuid,
                'hostname' => $agent->hostname,
                'os' => $agent->os,
                'os_version' => $agent->os_version,
                'arch' => $agent->arch,
                'agent_version' => $agent->agent_version,
                'ip' => $agent->ip,
                'status' => $agent->status,
                'current_interval' => $agent->current_interval,
                'backlog' => $agent->backlog,
                'clock_skew_s' => $agent->clock_skew_s,
                'last_metrics' => $agent->last_metrics,
                'last_metrics_at' => $agent->last_metrics_at?->toIso8601ZuluString(),
                'last_seen_at' => $agent->last_seen_at?->toIso8601ZuluString(),
                'watched' => $agent->isWatched(),
                'revoked_at' => $agent->revoked_at?->toIso8601ZuluString(),
                'cert_expires_at' => $agent->certificates->first()?->expires_at?->toIso8601ZuluString(),
            ],
            'alerts' => Alert::with('rule:id,name,metric')
                ->where('agent_id', $agent->id)
                ->latest('id')
                ->limit(15)
                ->get(),
            'commands' => $agent->commands()->latest('id')->limit(15)->get(),
            'events' => $agent->events()->latest('id')->limit(20)->get(['id', 'type', 'details', 'created_at']),
        ]);
    }

    public function watch(Agent $agent): JsonResponse
    {
        $agent->watch();

        return response()->json([
            'watched' => true,
            'ttl' => config('lanmon.watch_ttl'),
        ]);
    }

    public function metrics(Request $request, Agent $agent): JsonResponse
    {
        $range = (string) $request->query('range', '1h');

        if (in_array($range, ['24h', '7d'], true)) {
            $since = $range === '7d' ? now()->subDays(7) : now()->subHours(24);
            $rows = DB::table('metric_hourly')
                ->where('agent_id', $agent->id)
                ->where('hour', '>=', $since->utc()->format('Y-m-d H:i:s'))
                ->orderBy('hour')
                ->get(['hour', 'metrics', 'samples'])
                ->map(fn ($r) => [
                    'ts' => str_replace(' ', 'T', $r->hour).'Z',
                    'metrics' => json_decode($r->metrics, true) ?? [],
                    'samples' => $r->samples,
                ]);

            return response()->json(['kind' => 'hourly', 'range' => $range, 'points' => $rows]);
        }

        $since = $range === '6h' ? now()->subHours(6) : now()->subHour();
        $limit = $range === '6h' ? 2160 : 600;
        $rows = DB::table('metric_samples')
            ->where('agent_id', $agent->id)
            ->where('ts', '>=', $since->utc()->format('Y-m-d H:i:s'))
            ->orderByDesc('ts')
            ->limit($limit)
            ->get(['ts', 'metrics'])
            ->reverse()
            ->values()
            ->map(fn ($r) => [
                'ts' => str_replace(' ', 'T', $r->ts).'Z',
                'metrics' => json_decode($r->metrics, true) ?? [],
            ]);

        return response()->json(['kind' => 'raw', 'range' => $range, 'points' => $rows]);
    }

    public function queueCommand(Request $request, Agent $agent): JsonResponse
    {
        $data = $request->validate([
            'type' => ['required', 'string', 'in:'.implode(',', config('lanmon.command_types'))],
            'args' => ['nullable', 'array'],
        ]);

        $agent->watch();
        $cmd = AgentCommand::queue($agent, $data['type'], $data['args'] ?? [], requestedBy: 'ui');

        return response()->json(['command' => $cmd], 201);
    }

    public function revoke(Agent $agent): JsonResponse
    {
        $agent->update(['revoked_at' => now()]);
        $agent->certificates()->whereNull('revoked_at')->update(['revoked_at' => now()]);
        $agent->logEvent('revoked', ['by' => 'ui']);

        return response()->json(['revoked' => true]);
    }
}
