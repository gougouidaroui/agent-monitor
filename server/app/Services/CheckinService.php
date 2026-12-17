<?php

namespace App\Services;

use App\Jobs\EvaluateAgentAlerts;
use App\Models\Agent;
use App\Models\AgentCommand;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class CheckinService
{
    public function __construct(private IntervalPolicy $policy) {}

    /**
     * Stores one check-in in a single transaction. Returning normally means the whole batch was
     * committed (the agent then deletes it). Any exception becomes a 5xx and the agent resends.
     */
    public function handle(Agent $agent, array $p, ?string $ip): array
    {
        $now = now();
        [$raw, $hourly, $latest] = $this->splitSamples($agent, $p['samples'] ?? []);

        $commands = DB::transaction(function () use ($agent, $p, $ip, $now, $raw, $hourly, $latest) {
            foreach (array_chunk($raw, 500) as $chunk) {
                DB::table('metric_samples')->insertOrIgnore($chunk);
            }
            foreach (array_chunk($hourly, 500) as $chunk) {
                DB::table('metric_hourly')->insertOrIgnore($chunk);
            }

            $this->storeResults($agent, $p['results'] ?? [], $now);
            $commands = $this->claimCommands($agent, $now);

            $commandsPending = $commands->isNotEmpty() || $agent->commands()
                ->whereIn('status', ['queued', 'delivered'])->exists();
            $backlogLeft = max(0, (int) ($p['backlog'] ?? 0) - count($p['samples'] ?? []));

            $wasOffline = $agent->status === 'offline';
            $restarted = $agent->boot_id !== null && $agent->boot_id !== $p['boot_id'];
            $offlineSince = $agent->last_seen_at;

            $agent->fill([
                'status' => 'online',
                'last_seen_at' => $now,
                'boot_id' => $p['boot_id'],
                'agent_version' => $p['agent_version'] ?? $agent->agent_version,
                'ip' => $ip,
                'backlog' => $backlogLeft,
                'clock_skew_s' => (int) round(Carbon::parse($p['sent_at'])->getTimestamp() - $now->getTimestamp()),
                'current_interval' => $this->policy->for($agent, $backlogLeft, $commandsPending),
            ]);
            if ($latest && (! $agent->last_metrics_at || $latest['ts']->gt($agent->last_metrics_at))) {
                $agent->last_metrics = $latest['m'];
                $agent->last_metrics_at = $latest['ts'];
            }
            $agent->save();

            if ($wasOffline) {
                $agent->logEvent('online', ['offline_since' => $offlineSince?->toIso8601ZuluString()]);
            }
            if ($restarted) {
                $agent->logEvent('restarted', ['agent_version' => $agent->agent_version]);
            }

            return $commands;
        });

        $this->policy->recordCheckin();
        EvaluateAgentAlerts::dispatch($agent->id);

        $response = [
            'stored' => count($raw) + count($hourly),
            'server_time' => $now->utc()->format('Y-m-d\TH:i:s.v\Z'),
            'next_interval' => $agent->current_interval,
            'config_version' => $agent->config_version,
            'config' => null,
            'commands' => $commands->map->toWire()->values()->all(),
        ];
        if ((int) ($p['config_version'] ?? 0) !== $agent->config_version) {
            $response['config'] = (object) ($agent->config ?? []);
        }

        return $response;
    }

    /** @return array{0: array, 1: array, 2: ?array} raw rows, hourly rows, latest raw sample */
    private function splitSamples(Agent $agent, array $samples): array
    {
        $raw = $hourly = [];
        $latest = null;
        foreach ($samples as $s) {
            $ts = Carbon::parse($s['ts'])->utc();
            $m = (array) $s['m'];
            if ($s['kind'] === 'hourly') {
                $n = (int) ($m['_n'] ?? 0);
                unset($m['_n']);
                $hourly[] = [
                    'agent_id' => $agent->id,
                    'hour' => $ts->copy()->startOfHour()->format('Y-m-d H:i:s'),
                    'metrics' => json_encode((object) $m),
                    'samples' => $n,
                    'source' => 'agent',
                ];
            } else {
                $raw[] = [
                    'agent_id' => $agent->id,
                    'seq' => (int) $agent->seq_offset + (int) $s['seq'],
                    'ts' => $ts->format('Y-m-d H:i:s'),
                    'metrics' => json_encode((object) $m),
                ];
                if (! $latest || $ts->gt($latest['ts'])) {
                    $latest = ['ts' => $ts, 'm' => $m];
                }
            }
        }

        return [$raw, $hourly, $latest];
    }

    private function storeResults(Agent $agent, array $results, Carbon $now): void
    {
        foreach ($results as $r) {
            $status = in_array($r['status'], AgentCommand::FINAL, true) ? $r['status'] : 'error';
            AgentCommand::where('id', $r['command_id'])
                ->where('agent_id', $agent->id)
                ->whereNotIn('status', AgentCommand::FINAL)
                ->update([
                    'status' => $status,
                    'result' => isset($r['data']) ? json_encode($r['data']) : null,
                    'error' => isset($r['error']) ? mb_substr((string) $r['error'], 0, 2000) : null,
                    'finished_at' => isset($r['finished_at']) ? Carbon::parse($r['finished_at'])->utc() : $now,
                    'updated_at' => $now,
                ]);
        }
    }

    /** Queued commands, plus delivered ones whose response was apparently lost (redelivery). */
    private function claimCommands(Agent $agent, Carbon $now)
    {
        $grace = 2 * max($agent->current_interval, 1);
        $commands = AgentCommand::where('agent_id', $agent->id)
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', $now))
            ->where(fn ($q) => $q->where('status', 'queued')->orWhere(fn ($q) => $q
                ->where('status', 'delivered')
                ->where('attempts', '<', config('lanmon.command_max_attempts'))
                ->whereRaw('delivered_at < DATE_SUB(?, INTERVAL (timeout_s + ?) SECOND)', [$now, $grace])))
            ->orderBy('id')
            ->limit(10)
            ->lockForUpdate()
            ->get();

        foreach ($commands as $cmd) {
            $cmd->update(['status' => 'delivered', 'delivered_at' => $now, 'attempts' => $cmd->attempts + 1]);
        }

        return $commands;
    }
}
