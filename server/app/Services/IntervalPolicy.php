<?php

namespace App\Services;

use App\Models\Agent;
use Illuminate\Support\Facades\Cache;

/**
 * Decides each agent's next check-in interval. Keeps traffic steady and low:
 * - base interval (per agent, or the default)
 * - steady pace while an agent clears a backlog (bigger batches, not more requests)
 * - faster while someone is watching the machine or a command is waiting for its result
 * - everyone slows down proportionally when the server sees more check-ins than it should
 */
class IntervalPolicy
{
    public function for(Agent $agent, int $backlog = 0, bool $commandsPending = false): int
    {
        $c = config('lanmon');
        $interval = $agent->base_interval ?? $c['default_interval'];

        if ($backlog > 0) {
            $interval = max($interval, $c['backlog_min_interval']);
        }
        if ($commandsPending || $agent->isWatched()) {
            $interval = min($interval, $c['watched_interval']);
        }

        $load = $this->currentLoad();
        $limit = max(1, $c['max_checkins_per_sec']);
        if ($load > $limit) {
            $interval = (int) ceil($interval * $load / $limit);
        }

        return (int) min(max($interval, $c['min_interval']), $c['max_interval']);
    }

    public function recordCheckin(): void
    {
        $key = 'checkins:'.now()->format('YmdHi');
        Cache::add($key, 0, 180);
        Cache::increment($key);
    }

    /** Check-ins per second over the previous full minute. */
    public function currentLoad(): float
    {
        return ((int) Cache::get('checkins:'.now()->subMinute()->format('YmdHi'), 0)) / 60;
    }
}
