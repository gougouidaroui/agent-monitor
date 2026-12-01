<?php

namespace App\Console\Commands;

use App\Models\AgentCommand;
use Illuminate\Console\Command;

class ExpireCommands extends Command
{
    protected $signature = 'lanmon:expire-commands';

    protected $description = 'Expire undelivered commands and time out delivered ones that never answered';

    public function handle(): int
    {
        $now = now();
        $expired = AgentCommand::where('status', 'queued')->where('expires_at', '<', $now)
            ->update(['status' => 'expired', 'finished_at' => $now, 'updated_at' => $now]);

        $grace = 2 * (int) config('lanmon.max_interval');
        $timedOut = AgentCommand::where('status', 'delivered')
            ->whereRaw('delivered_at < DATE_SUB(?, INTERVAL (timeout_s + ?) SECOND)', [$now, $grace])
            ->where(fn ($q) => $q->where('attempts', '>=', config('lanmon.command_max_attempts'))
                ->orWhere('expires_at', '<', $now))
            ->update(['status' => 'timeout', 'error' => 'no result from agent', 'finished_at' => $now, 'updated_at' => $now]);

        $this->info("expired {$expired}, timed out {$timedOut}");

        return self::SUCCESS;
    }
}
