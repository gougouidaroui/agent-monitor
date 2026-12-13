<?php

namespace Tests\Feature;

use App\Jobs\EvaluateAgentAlerts;
use App\Models\Agent;
use App\Models\Alert;
use App\Models\AlertRule;
use App\Models\AlertState;
use App\Models\EnrollmentToken;
use App\Services\AlertEvaluator;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class AlertingTest extends TestCase
{
    use RefreshDatabase;

    private function makeAgent(array $overrides = []): array
    {
        [, $enr] = EnrollmentToken::issue('alerts');
        $res = $this->postJson('/api/v1/enroll', [
            'enrollment_token' => $enr,
            'hostname' => 'srv-01',
            'machine_id' => 'mid-'.Str::random(8),
        ])->assertCreated()->json();

        $agent = Agent::where('uuid', $res['agent_id'])->firstOrFail();
        if ($overrides) {
            $agent->update($overrides);
        }

        return [$agent->fresh(), $res['agent_token']];
    }

    private function sendSamples(Agent $agent, string $token, array $samples): void
    {
        $this->withToken($token)->postJson('/api/v1/checkin', [
            'agent_id' => $agent->uuid,
            'boot_id' => '11111111-1111-4111-8111-111111111111',
            'agent_version' => '0.1.0',
            'sent_at' => now()->utc()->format('Y-m-d\TH:i:s\Z'),
            'backlog' => 0,
            'config_version' => 1,
            'samples' => $samples,
            'results' => [],
        ])->assertOk();
    }

    public function test_sustained_threshold_requires_continuous_breach_for_duration(): void
    {
        Http::fake();
        config()->set('lanmon.alert_webhook_url', 'https://hooks.example.test/alerts');

        [$agent, $token] = $this->makeAgent();
        $rule = AlertRule::create([
            'name' => 'High CPU',
            'metric' => 'cpu',
            'operator' => '>',
            'threshold' => 90,
            'for_seconds' => 120,
            'severity' => 'critical',
        ]);

        $t0 = Carbon::parse('2026-12-01T10:00:00Z');

        // 1) Single breaching sample: 0s < 120s -> must not fire
        $this->sendSamples($agent, $token, [
            ['seq' => 1, 'ts' => $t0->toIso8601ZuluString(), 'kind' => 'raw', 'm' => ['cpu' => 95]],
        ]);
        $this->assertSame(0, Alert::count());

        // 2) Dip below threshold breaks continuity -> must not fire
        $this->sendSamples($agent, $token, [
            ['seq' => 2, 'ts' => $t0->copy()->addSeconds(60)->toIso8601ZuluString(), 'kind' => 'raw', 'm' => ['cpu' => 95]],
            ['seq' => 3, 'ts' => $t0->copy()->addSeconds(90)->toIso8601ZuluString(), 'kind' => 'raw', 'm' => ['cpu' => 75]],
            ['seq' => 4, 'ts' => $t0->copy()->addSeconds(130)->toIso8601ZuluString(), 'kind' => 'raw', 'm' => ['cpu' => 95]],
        ]);
        $this->assertSame(0, Alert::count());

        // 3) Continuous breach from +130s through +260s (130s >= 120s) -> fires once & hits webhook
        $this->sendSamples($agent, $token, [
            ['seq' => 5, 'ts' => $t0->copy()->addSeconds(190)->toIso8601ZuluString(), 'kind' => 'raw', 'm' => ['cpu' => 96]],
            ['seq' => 6, 'ts' => $t0->copy()->addSeconds(260)->toIso8601ZuluString(), 'kind' => 'raw', 'm' => ['cpu' => 98]],
        ]);

        $alert = Alert::where('alert_rule_id', $rule->id)->firstOrFail();
        $this->assertSame('firing', $alert->status);
        $this->assertSame(98.0, $alert->trigger_value);
        Http::assertSentCount(1);
    }

    public function test_outage_gap_does_not_falsely_satisfy_sustained_window(): void
    {
        [$agent, $token] = $this->makeAgent(['current_interval' => 30]);
        AlertRule::create([
            'name' => 'High CPU',
            'metric' => 'cpu',
            'operator' => '>',
            'threshold' => 90,
            'for_seconds' => 120,
        ]);

        $t0 = Carbon::parse('2026-12-01T10:00:00Z');
        // Sample at 10:00:00, then 10-minute gap, then one sample at 10:10:00 -> gap > maxGap (180s)
        $this->sendSamples($agent, $token, [
            ['seq' => 1, 'ts' => $t0->toIso8601ZuluString(), 'kind' => 'raw', 'm' => ['cpu' => 95]],
            ['seq' => 2, 'ts' => $t0->copy()->addMinutes(10)->toIso8601ZuluString(), 'kind' => 'raw', 'm' => ['cpu' => 96]],
        ]);

        $this->assertSame(0, Alert::count());
    }

    public function test_hysteresis_prevents_flapping_between_trigger_and_recover(): void
    {
        [$agent, $token] = $this->makeAgent();
        AlertRule::create([
            'name' => 'CPU Hysteresis',
            'metric' => 'cpu',
            'operator' => '>',
            'threshold' => 90,
            'recover_threshold' => 80,
            'for_seconds' => 0,
        ]);

        $t0 = Carbon::parse('2026-12-01T10:00:00Z');
        $this->sendSamples($agent, $token, [
            ['seq' => 1, 'ts' => $t0->toIso8601ZuluString(), 'kind' => 'raw', 'm' => ['cpu' => 92]],
        ]);
        $alert = Alert::firstOrFail();
        $this->assertSame('firing', $alert->status);

        // Drops to 85 (below 90, still above 80) -> stays firing
        $this->sendSamples($agent, $token, [
            ['seq' => 2, 'ts' => $t0->copy()->addSeconds(30)->toIso8601ZuluString(), 'kind' => 'raw', 'm' => ['cpu' => 85]],
        ]);
        $this->assertSame('firing', $alert->fresh()->status);

        // Drops to 80 (meets recover_threshold <= 80) -> resolves
        $this->sendSamples($agent, $token, [
            ['seq' => 3, 'ts' => $t0->copy()->addSeconds(60)->toIso8601ZuluString(), 'kind' => 'raw', 'm' => ['cpu' => 80]],
        ]);
        $this->assertSame('resolved', $alert->fresh()->status);
    }

    public function test_cooldown_repeat_reminders_and_acknowledgement(): void
    {
        Http::fake();
        config()->set('lanmon.alert_webhook_url', 'https://hooks.example.test/alerts');

        [$agent] = $this->makeAgent();
        $rule = AlertRule::create([
            'name' => 'High Mem',
            'metric' => 'mem',
            'operator' => '>=',
            'threshold' => 90,
            'for_seconds' => 0,
            'cooldown_seconds' => 300,
            'repeat_seconds' => 600,
            'severity' => 'warning',
        ]);
        $evaluator = app(AlertEvaluator::class);
        $base = Carbon::parse('2026-12-01T12:00:00Z');

        // t=0: fires & notifies (HTTP #1)
        $agent->update(['last_metrics' => ['mem' => 92], 'last_metrics_at' => $base]);
        $evaluator->evaluateAgent($agent, $base);
        Http::assertSentCount(1);

        // t=60: resolves & notifies resolved (HTTP #2)
        $agent->update(['last_metrics' => ['mem' => 70], 'last_metrics_at' => $base->copy()->addSeconds(60)]);
        $evaluator->evaluateAgent($agent, $base->copy()->addSeconds(60));
        Http::assertSentCount(2);

        // t=120: re-fires inside 300s cooldown -> Alert #2 opened, notification suppressed!
        $agent->update(['last_metrics' => ['mem' => 95], 'last_metrics_at' => $base->copy()->addSeconds(120)]);
        $evaluator->evaluateAgent($agent, $base->copy()->addSeconds(120));
        $alert2 = Alert::latest('id')->firstOrFail();
        $this->assertSame('firing', $alert2->status);
        $this->assertNull($alert2->last_notified_at);
        Http::assertSentCount(2);

        // t=180: resolves while still suppressed -> no orphan resolved notification
        $agent->update(['last_metrics' => ['mem' => 60], 'last_metrics_at' => $base->copy()->addSeconds(180)]);
        $evaluator->evaluateAgent($agent, $base->copy()->addSeconds(180));
        Http::assertSentCount(2);

        // t=400: cooldown (>300s since t=0) expired -> fires & notifies (HTTP #3)
        $agent->update(['last_metrics' => ['mem' => 96], 'last_metrics_at' => $base->copy()->addSeconds(400)]);
        $evaluator->evaluateAgent($agent, $base->copy()->addSeconds(400));
        $alert3 = Alert::latest('id')->firstOrFail();
        $this->assertNotNull($alert3->last_notified_at);
        Http::assertSentCount(3);

        // t=1050: repeat_seconds (600s) elapsed -> sends reminder (HTTP #4) and updates peak_value
        $agent->update(['last_metrics' => ['mem' => 98], 'last_metrics_at' => $base->copy()->addSeconds(1050)]);
        $evaluator->evaluateAgent($agent, $base->copy()->addSeconds(1050));
        $this->assertSame(98.0, $alert3->fresh()->peak_value);
        Http::assertSentCount(4);

        // Acknowledge Alert #3 -> t=1700 does NOT send another reminder
        $this->artisan('lanmon:alert', ['action' => 'ack', 'target' => (string) $alert3->id, '--by' => 'alice'])
            ->assertExitCode(0);
        $agent->update(['last_metrics' => ['mem' => 99], 'last_metrics_at' => $base->copy()->addSeconds(1700)]);
        $evaluator->evaluateAgent($agent, $base->copy()->addSeconds(1700));
        $this->assertSame(99.0, $alert3->fresh()->peak_value);
        Http::assertSentCount(4);
    }

    public function test_wildcard_disk_tracks_each_mount_and_resolves_removed_mounts(): void
    {
        [$agent, $token] = $this->makeAgent();
        $rule = AlertRule::create([
            'name' => 'Disk Full',
            'metric' => 'disk.*',
            'operator' => '>=',
            'threshold' => 90,
            'for_seconds' => 0,
        ]);

        $t0 = Carbon::parse('2026-12-01T10:00:00Z');
        $this->sendSamples($agent, $token, [[
            'seq' => 1, 'ts' => $t0->toIso8601ZuluString(), 'kind' => 'raw',
            'm' => ['disk./' => 92, 'disk./home' => 45, 'disk./mnt/usb' => 95],
        ]]);

        $firingTargets = Alert::where('alert_rule_id', $rule->id)->where('status', 'firing')
            ->orderBy('target')->pluck('target')->all();
        $this->assertSame(['disk./', 'disk./mnt/usb'], $firingTargets);

        // USB drive unmounted: disappears from metrics -> auto-resolves, while disk./ stays firing
        $this->sendSamples($agent, $token, [[
            'seq' => 2, 'ts' => $t0->copy()->addSeconds(30)->toIso8601ZuluString(), 'kind' => 'raw',
            'm' => ['disk./' => 93, 'disk./home' => 45],
        ]]);

        $this->assertSame('firing', AlertState::where('target', 'disk./')->value('state'));
        $this->assertSame('ok', AlertState::where('target', 'disk./mnt/usb')->value('state'));
    }

    public function test_offline_rule_fires_after_duration_and_resolves_on_checkin(): void
    {
        [$agent, $token] = $this->makeAgent(['last_seen_at' => now()->subMinutes(5)]);
        $rule = AlertRule::create([
            'name' => 'Host Down',
            'metric' => 'offline',
            'for_seconds' => 60,
            'severity' => 'critical',
        ]);

        // Marked offline now: 0s < 60s -> does not fire yet
        $this->artisan('lanmon:mark-offline')->assertExitCode(0);
        $this->assertSame('offline', $agent->fresh()->status);
        $this->assertSame(0, Alert::where('alert_rule_id', $rule->id)->count());

        // Backdate the offline event to 90s ago and run evaluator -> fires
        $agent->events()->where('type', 'offline')->update(['created_at' => now()->subSeconds(90)]);
        $this->artisan('lanmon:evaluate-alerts', ['--agent' => (string) $agent->id])->assertExitCode(0);
        $this->assertSame(1, Alert::where('alert_rule_id', $rule->id)->where('status', 'firing')->count());

        // Agent checks back in -> resolves
        $this->sendSamples($agent, $token, []);
        $this->assertSame('online', $agent->fresh()->status);
        $this->assertSame('resolved', Alert::where('alert_rule_id', $rule->id)->firstOrFail()->status);
    }

    public function test_alert_cli_add_disable_and_list(): void
    {
        [$agent, $token] = $this->makeAgent();
        $this->artisan('lanmon:alert', [
            'action' => 'add',
            '--name' => 'Swap Alert',
            '--metric' => 'swap',
            '--op' => '>',
            '--threshold' => '50',
            '--recover' => '30',
            '--cooldown' => '60',
            '--severity' => 'info',
        ])->assertExitCode(0);

        $rule = AlertRule::firstOrFail();
        $this->sendSamples($agent, $token, [[
            'seq' => 1, 'ts' => now()->utc()->format('Y-m-d\TH:i:s\Z'), 'kind' => 'raw', 'm' => ['swap' => 75],
        ]]);
        $this->assertSame('firing', Alert::firstOrFail()->status);

        // Disabling the rule via CLI resolves open alerts for it
        $this->artisan('lanmon:alert', ['action' => 'disable', 'target' => (string) $rule->id])->assertExitCode(0);
        $this->assertSame('resolved', Alert::firstOrFail()->status);
        $this->artisan('lanmon:alert', ['action' => 'rules'])->assertExitCode(0);
        $this->artisan('lanmon:alert', ['action' => 'list', '--all' => true])->assertExitCode(0);
    }

    public function test_evaluate_agent_alerts_job_is_unique_until_processing_with_ttl(): void
    {
        $job = new EvaluateAgentAlerts(42);

        $this->assertInstanceOf(ShouldBeUniqueUntilProcessing::class, $job);
        $this->assertSame(120, $job->uniqueFor);
        $this->assertSame('42', $job->uniqueId());
    }

    public function test_offline_rule_duration_does_not_widen_metric_sample_lookback(): void
    {
        [$agent, $token] = $this->makeAgent();
        AlertRule::create([
            'name' => 'Long Offline',
            'metric' => 'offline',
            'for_seconds' => 3600,
            'severity' => 'critical',
        ]);
        AlertRule::create([
            'name' => 'High CPU',
            'metric' => 'cpu',
            'operator' => '>',
            'threshold' => 80,
            'for_seconds' => 60,
            'severity' => 'warning',
        ]);

        $t0 = Carbon::parse('2026-12-01 12:00:00', 'UTC');
        $this->sendSamples($agent, $token, [[
            'seq' => 1, 'ts' => $t0->toIso8601ZuluString(), 'kind' => 'raw', 'm' => ['cpu' => 95],
        ]]);

        DB::flushQueryLog();
        DB::enableQueryLog();
        app(AlertEvaluator::class)->evaluateAgent($agent->fresh());
        $sampleQueries = array_values(array_filter(
            DB::getQueryLog(),
            fn (array $q) => str_contains($q['query'], 'metric_samples')
        ));
        DB::disableQueryLog();

        $this->assertCount(1, $sampleQueries);
        // maxFor should come from the 60s cpu rule (60 + 180s gap = 240s), not the 3600s offline rule
        $this->assertSame(
            $t0->copy()->subSeconds(240)->format('Y-m-d H:i:s'),
            $sampleQueries[0]['bindings'][1],
        );
    }
}
