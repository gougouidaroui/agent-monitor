<?php

namespace App\Console\Commands;

use App\Models\Agent;
use App\Models\AgentCommand;
use Illuminate\Console\Command;

class AgentAdmin extends Command
{
    protected $signature = 'lanmon:agent
        {action : list | show | command | revoke | watch}
        {agent? : agent id (numeric), uuid or hostname}
        {type? : command type, for action=command}
        {--args={} : JSON args for the command}
        {--wait=0 : seconds to wait for the command result}';

    protected $description = 'Inspect and manage agents from the CLI (until the web UI exists)';

    public function handle(): int
    {
        $action = $this->argument('action');
        if ($action === 'list') {
            $this->table(['id', 'hostname', 'os', 'status', 'interval', 'backlog', 'last seen', 'cpu', 'mem'],
                Agent::orderBy('hostname')->get()->map(fn (Agent $a) => [
                    $a->id, $a->hostname, $a->os, $a->revoked_at ? 'revoked' : $a->status, $a->current_interval,
                    $a->backlog, $a->last_seen_at?->diffForHumans(), $a->last_metrics['cpu'] ?? '-', $a->last_metrics['mem'] ?? '-',
                ]));

            return self::SUCCESS;
        }

        $key = (string) $this->argument('agent');
        $agent = Agent::where('id', ctype_digit($key) ? (int) $key : 0)->orWhere('uuid', $key)->orWhere('hostname', $key)->first();
        if (! $agent) {
            $this->error("agent not found: {$key}");

            return self::FAILURE;
        }

        switch ($action) {
            case 'show':
                $this->line(json_encode($agent->toArray() + [
                    'recent_events' => $agent->events()->latest('id')->limit(10)->get(['type', 'details', 'created_at']),
                ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

                return self::SUCCESS;
            case 'revoke':
                $agent->update(['revoked_at' => now()]);
                $agent->certificates()->whereNull('revoked_at')->update(['revoked_at' => now()]);
                $agent->logEvent('revoked');
                $this->info("revoked {$agent->hostname}");

                return self::SUCCESS;
            case 'watch':
                $agent->watch();
                $this->info("watching {$agent->hostname} for ".config('lanmon.watch_ttl').'s');

                return self::SUCCESS;
            case 'command':
                $cmd = AgentCommand::queue($agent, (string) $this->argument('type'),
                    json_decode((string) $this->option('args'), true) ?? [], requestedBy: 'cli');
                $this->info("queued command #{$cmd->id}");
                $deadline = time() + (int) $this->option('wait');
                while (time() < $deadline) {
                    sleep(1);
                    $cmd->refresh();
                    if (in_array($cmd->status, AgentCommand::FINAL, true)) {
                        $this->line(json_encode($cmd->only(['status', 'error', 'result']), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

                        return self::SUCCESS;
                    }
                }
                $this->comment("status: {$cmd->fresh()->status}");

                return self::SUCCESS;
        }
        $this->error("unknown action: {$action}");

        return self::FAILURE;
    }
}
