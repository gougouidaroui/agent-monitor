<?php

namespace App\Services;

use App\Models\Agent;
use App\Models\Alert;
use App\Models\AlertRule;
use App\Models\AlertState;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class AlertEvaluator
{
    public function __construct(private AlertNotifier $notifier) {}

    public function evaluateAgent(Agent $agent, ?Carbon $now = null): void
    {
        if ($agent->revoked_at !== null) {
            return;
        }
        $now ??= now();

        $rules = AlertRule::where('enabled', true)
            ->where(fn ($q) => $q->whereNull('agent_id')->orWhere('agent_id', $agent->id))
            ->get();

        // Preload all alert states for this agent once to avoid N+1 queries per (rule, target)
        $states = AlertState::where('agent_id', $agent->id)->with('rule')->get();
        $statesByKey = $states->keyBy(fn (AlertState $s) => $s->alert_rule_id.':'.$s->target);

        // Resolve any open states belonging to rules that were disabled or no longer apply
        $activeRuleIds = array_flip($rules->pluck('id')->all());
        foreach ($states as $s) {
            if ($s->state === 'firing' && ! isset($activeRuleIds[$s->alert_rule_id]) && $s->rule) {
                $this->resolveState($s->rule, $agent, $s->target, $s->last_value, $now, 'rule disabled');
            }
        }

        $sampleCache = null;
        $maxFor = (int) $rules->where('metric', '!=', 'offline')->max('for_seconds');

        foreach ($rules as $rule) {
            if ($rule->metric === 'offline') {
                $this->evaluateOfflineRule($rule, $agent, $now);

                continue;
            }

            $targets = $rule->extractTargets($agent->last_metrics ?? []);
            $seenTargets = [];

            foreach ($targets as $item) {
                $seenTargets[$item['target']] = true;
                $existing = $statesByKey->get($rule->id.':'.$item['target']);
                $this->evaluateMetricTarget($rule, $agent, $item['target'], $item['metric'], $item['value'], $now, $sampleCache, $maxFor, $existing);
            }

            // If a wildcard target disappeared (e.g. unmounted disk), resolve any open alert for it
            foreach ($states as $s) {
                if ($s->alert_rule_id === $rule->id && $s->state === 'firing' && ! isset($seenTargets[$s->target])) {
                    $this->resolveState($rule, $agent, $s->target, $s->last_value, $now, 'metric absent');
                }
            }
        }
    }

    private function evaluateOfflineRule(AlertRule $rule, Agent $agent, Carbon $now): void
    {
        if ($agent->status !== 'offline') {
            $this->resolveIfOpen($rule, $agent, '', null, $now);

            return;
        }

        $offlineSince = $agent->events()->where('type', 'offline')->latest('id')->value('created_at');
        $since = $offlineSince ? Carbon::parse($offlineSince) : ($agent->last_seen_at ?? $now);

        if ($rule->for_seconds === 0 || $since->lte($now->copy()->subSeconds($rule->for_seconds))) {
            $minutes = (int) round($since->diffInSeconds($now, true) / 60);
            $this->fireOrUpdate($rule, $agent, '', null, $now,
                "{$agent->hostname} is offline".($minutes > 0 ? " ({$minutes}m)" : ''));
        }
    }

    private function evaluateMetricTarget(
        AlertRule $rule,
        Agent $agent,
        string $target,
        string $metricKey,
        float $value,
        Carbon $now,
        ?Collection &$sampleCache,
        int $maxFor,
        ?AlertState $existing = null,
    ): void {
        $isFiring = $existing?->state === 'firing';

        if ($isFiring) {
            if ($rule->recovers($value)) {
                $this->resolveState($rule, $agent, $target, $value, $now);
            } else {
                $this->fireOrUpdate($rule, $agent, $target, $value, $now,
                    $this->formatSummary($rule, $agent, $metricKey, $value));
            }

            return;
        }

        // Currently OK: fast-path out if the latest reading does not breach
        if (! $rule->breaches($value)) {
            return;
        }

        if ($rule->for_seconds === 0 || $this->sustainedBreach($rule, $agent, $metricKey, $sampleCache, $maxFor)) {
            $this->fireOrUpdate($rule, $agent, $target, $value, $now,
                $this->formatSummary($rule, $agent, $metricKey, $value));
        }
    }

    private function sustainedBreach(AlertRule $rule, Agent $agent, string $metricKey, ?Collection &$sampleCache, int $maxFor): bool
    {
        if (! $agent->last_metrics_at) {
            return false;
        }

        $latestTs = $agent->last_metrics_at->copy()->utc();
        $windowStart = $latestTs->copy()->subSeconds($rule->for_seconds);
        $maxGap = max(3 * max($agent->current_interval, 10), 180);

        if ($sampleCache === null) {
            $sampleCache = DB::table('metric_samples')
                ->where('agent_id', $agent->id)
                ->where('ts', '>=', $latestTs->copy()->subSeconds($maxFor + $maxGap)->format('Y-m-d H:i:s'))
                ->where('ts', '<=', $latestTs->format('Y-m-d H:i:s'))
                ->orderBy('ts')
                ->get(['ts', 'metrics'])
                ->map(fn ($r) => (object) [
                    'ts' => Carbon::parse($r->ts, 'UTC'),
                    'metrics' => json_decode($r->metrics, true) ?? [],
                ]);
        }

        $inWindow = [];
        $anchor = null;
        foreach ($sampleCache as $s) {
            if (! array_key_exists($metricKey, $s->metrics) || ! is_numeric($s->metrics[$metricKey])) {
                continue;
            }
            if ($s->ts->lt($windowStart)) {
                $anchor = $s;
            } else {
                $inWindow[] = $s;
            }
        }

        if ($inWindow === []) {
            return false;
        }

        // Every sample in [windowStart, latestTs] must breach, with no outage-sized gaps
        $prevTs = null;
        foreach ($inWindow as $s) {
            if (! $rule->breaches((float) $s->metrics[$metricKey])) {
                return false;
            }
            if ($prevTs !== null && $prevTs->diffInSeconds($s->ts, true) > $maxGap) {
                return false;
            }
            $prevTs = $s->ts;
        }

        $firstTs = $inWindow[0]->ts;
        if ($firstTs->lte($windowStart)) {
            return true;
        }

        // First sample inside window came after windowStart: confirm an anchor just before windowStart also breached
        return $anchor !== null
            && $anchor->ts->diffInSeconds($firstTs, true) <= $maxGap
            && $rule->breaches((float) $anchor->metrics[$metricKey]);
    }

    private function fireOrUpdate(AlertRule $rule, Agent $agent, string $target, ?float $value, Carbon $now, string $summary): void
    {
        $notifyEvent = null;
        $alertToNotify = null;

        DB::transaction(function () use ($rule, $agent, $target, $value, $now, $summary, &$notifyEvent, &$alertToNotify) {
            DB::table('alert_states')->insertOrIgnore([
                'alert_rule_id' => $rule->id,
                'agent_id' => $agent->id,
                'target' => $target,
                'state' => 'ok',
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            /** @var AlertState $state */
            $state = AlertState::where('alert_rule_id', $rule->id)
                ->where('agent_id', $agent->id)
                ->where('target', $target)
                ->lockForUpdate()
                ->firstOrFail();

            $cooldownReady = $state->last_notified_at === null
                || $state->last_notified_at->lte($now->copy()->subSeconds($rule->cooldown_seconds));

            if ($state->state !== 'firing') {
                $state->update([
                    'state' => 'firing',
                    'last_value' => $value,
                    'opened_at' => $now,
                    'acknowledged_at' => null,
                    'acknowledged_by' => null,
                    'last_notified_at' => $cooldownReady ? $now : $state->last_notified_at,
                ]);

                $alert = Alert::create([
                    'alert_rule_id' => $rule->id,
                    'agent_id' => $agent->id,
                    'target' => $target,
                    'severity' => $rule->severity,
                    'status' => 'firing',
                    'trigger_value' => $value,
                    'peak_value' => $value,
                    'summary' => $summary,
                    'fired_at' => $now,
                    'last_notified_at' => $cooldownReady ? $now : null,
                ]);

                if ($cooldownReady) {
                    $notifyEvent = 'firing';
                    $alertToNotify = $alert;
                }

                return;
            }

            // Already firing: update value/peak and check deferred cooldown or repeat reminder
            $state->update(['last_value' => $value]);

            $alert = Alert::where('alert_rule_id', $rule->id)
                ->where('agent_id', $agent->id)
                ->where('target', $target)
                ->where('status', 'firing')
                ->latest('id')
                ->first();

            if (! $alert) {
                return;
            }

            $updates = ['summary' => $summary];
            if ($value !== null) {
                $updates['peak_value'] = $this->moreExtreme($rule, $alert->peak_value, $value);
            }

            $acked = $state->acknowledged_at !== null || $alert->acknowledged_at !== null;
            if (! $acked && $cooldownReady) {
                if ($alert->last_notified_at === null) {
                    $notifyEvent = 'firing'; // initial fire was inside cooldown, which has now expired
                } elseif ($rule->repeat_seconds !== null
                    && $alert->last_notified_at->lte($now->copy()->subSeconds($rule->repeat_seconds))) {
                    $notifyEvent = 'reminder';
                }
            }

            if ($notifyEvent !== null) {
                $updates['last_notified_at'] = $now;
                $state->update(['last_notified_at' => $now]);
                $alertToNotify = $alert;
            }

            $alert->update($updates);
        });

        if ($notifyEvent !== null && $alertToNotify !== null) {
            $this->notifier->notify($alertToNotify->fresh(), $notifyEvent);
        }
    }

    private function resolveIfOpen(AlertRule $rule, Agent $agent, string $target, ?float $value, Carbon $now): void
    {
        $open = AlertState::where('alert_rule_id', $rule->id)
            ->where('agent_id', $agent->id)
            ->where('target', $target)
            ->where('state', 'firing')
            ->exists();

        if ($open) {
            $this->resolveState($rule, $agent, $target, $value, $now);
        }
    }

    private function resolveState(?AlertRule $rule, Agent $agent, string $target, ?float $value, Carbon $now, ?string $reason = null): void
    {
        $resolvedAlert = null;
        $shouldNotify = false;

        DB::transaction(function () use ($rule, $agent, $target, $value, $now, $reason, &$resolvedAlert, &$shouldNotify) {
            if (! $rule) {
                return;
            }

            $state = AlertState::where('alert_rule_id', $rule->id)
                ->where('agent_id', $agent->id)
                ->where('target', $target)
                ->lockForUpdate()
                ->first();

            if (! $state || $state->state !== 'firing') {
                return;
            }

            $state->update([
                'state' => 'ok',
                'last_value' => $value,
                'resolved_at' => $now,
                'acknowledged_at' => null,
                'acknowledged_by' => null,
            ]);

            $alert = Alert::where('alert_rule_id', $rule->id)
                ->where('agent_id', $agent->id)
                ->where('target', $target)
                ->where('status', 'firing')
                ->latest('id')
                ->first();

            if ($alert) {
                $summary = $reason ? "{$alert->summary} ({$reason})" : $alert->summary;
                $alert->update([
                    'status' => 'resolved',
                    'resolved_at' => $now,
                    'summary' => $summary,
                ]);
                $resolvedAlert = $alert;
                $shouldNotify = $rule->notify_on_resolve && $alert->last_notified_at !== null;
            }
        });

        if ($shouldNotify && $resolvedAlert !== null) {
            $this->notifier->notify($resolvedAlert->fresh(), 'resolved');
        }
    }

    private function moreExtreme(AlertRule $rule, ?float $current, float $candidate): float
    {
        if ($current === null) {
            return $candidate;
        }

        return in_array($rule->operator, ['<', '<='], true)
            ? min($current, $candidate)
            : max($current, $candidate);
    }

    private function formatSummary(AlertRule $rule, Agent $agent, string $metric, float $value): string
    {
        $val = rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
        $thr = rtrim(rtrim(number_format((float) $rule->threshold, 2, '.', ''), '0'), '.');

        return "{$agent->hostname}: {$metric} = {$val} ({$rule->operator} {$thr})";
    }
}
