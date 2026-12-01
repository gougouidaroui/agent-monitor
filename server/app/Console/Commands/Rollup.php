<?php

namespace App\Console\Commands;

use App\Services\MetricsRollup;
use Illuminate\Console\Command;

class Rollup extends Command
{
    protected $signature = 'lanmon:rollup {--hours=3 : how many complete past hours to (re)compute}';

    protected $description = 'Build hourly min/avg/max from raw samples';

    public function handle(MetricsRollup $rollup): int
    {
        $last = now()->utc()->startOfHour()->subHour();
        for ($i = (int) $this->option('hours') - 1; $i >= 0; $i--) {
            $hour = $last->copy()->subHours($i);
            $n = $rollup->rollupHour($hour);
            $this->line("{$hour->format('Y-m-d H:00')}: {$n} agent(s)");
        }

        return self::SUCCESS;
    }
}
