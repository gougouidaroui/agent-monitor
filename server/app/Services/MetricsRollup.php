<?php

namespace App\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Server-side history management: hourly rollups of raw samples and chunked retention pruning. */
class MetricsRollup
{
    /** Builds hourly min/avg/max from raw samples for one hour. Agent-sent hourly rows are left alone. */
    public function rollupHour(Carbon $hour): int
    {
        $from = $hour->copy()->utc()->startOfHour();
        $to = $from->copy()->addHour();

        $agg = [];   // agent_id => [metric => [min, sum, max, count]]
        $counts = [];
        $rows = DB::table('metric_samples')
            ->where('ts', '>=', $from)->where('ts', '<', $to)
            ->orderBy('agent_id')
            ->select('agent_id', 'metrics')
            ->cursor();
        foreach ($rows as $row) {
            $a = $row->agent_id;
            $counts[$a] = ($counts[$a] ?? 0) + 1;
            foreach ((array) json_decode($row->metrics, true) as $k => $v) {
                if (! is_int($v) && ! is_float($v)) {
                    continue;
                }
                $s = $agg[$a][$k] ?? [INF, 0.0, -INF, 0];
                $agg[$a][$k] = [min($s[0], $v), $s[1] + $v, max($s[2], $v), $s[3] + 1];
            }
        }

        $written = 0;
        foreach ($agg as $agentId => $metrics) {
            $out = [];
            foreach ($metrics as $k => [$min, $sum, $max, $n]) {
                $out[$k] = [round($min, 3), round($sum / $n, 3), round($max, 3)];
            }
            $existing = DB::table('metric_hourly')->where('agent_id', $agentId)->where('hour', $from)->value('source');
            if ($existing === 'agent') {
                continue;
            }
            DB::table('metric_hourly')->upsert([[
                'agent_id' => $agentId,
                'hour' => $from->format('Y-m-d H:i:s'),
                'metrics' => json_encode((object) $out),
                'samples' => $counts[$agentId],
                'source' => 'server',
            ]], ['agent_id', 'hour'], ['metrics', 'samples']);
            $written++;
        }

        return $written;
    }

    /** Deletes rows older than $before in chunks, so the table is never locked for long. */
    public function pruneTable(string $table, string $column, Carbon $before, int $chunk = 10_000): int
    {
        $total = 0;
        do {
            $n = DB::table($table)->where($column, '<', $before)->limit($chunk)->delete();
            $total += $n;
        } while ($n === $chunk);

        return $total;
    }
}
