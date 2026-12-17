<?php

namespace Tests\Feature;

use App\Models\Agent;
use App\Models\AgentCommand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class SchedulerCommandsTest extends TestCase
{
    use RefreshDatabase;

    private function makeAgent(array $attrs = []): Agent
    {
        return Agent::create(array_merge([
            'uuid' => (string) Str::uuid(),
            'token_hash' => hash('sha256', Str::random(32)),
            'hostname' => 'host-'.Str::random(5),
            'machine_id' => 'mid-'.Str::random(8),
            'status' => 'online',
            'current_interval' => 30,
            'last_seen_at' => now(),
        ], $attrs));
    }

    public function test_mark_offline_uses_per_agent_interval_and_floor(): void
    {
        $staleDefault = $this->makeAgent(['current_interval' => 30, 'last_seen_at' => now()->subSeconds(100)]);
        $slowedDown = $this->makeAgent(['current_interval' => 120, 'last_seen_at' => now()->subSeconds(200)]); // 3*120 = 360 > 200
        $staleSlowed = $this->makeAgent(['current_interval' => 120, 'last_seen_at' => now()->subSeconds(400)]);
        $floorBound = $this->makeAgent(['current_interval' => 10, 'last_seen_at' => now()->subSeconds(50)]); // floor is 90s

        $this->artisan('lanmon:mark-offline')->assertExitCode(0);

        $this->assertSame('offline', $staleDefault->fresh()->status);
        $this->assertSame('online', $slowedDown->fresh()->status);
        $this->assertSame('offline', $staleSlowed->fresh()->status);
        $this->assertSame('online', $floorBound->fresh()->status);
        $this->assertDatabaseHas('agent_events', ['agent_id' => $staleDefault->id, 'type' => 'offline']);
    }

    public function test_expire_commands_expires_queued_and_times_out_stuck_delivered(): void
    {
        $agent = $this->makeAgent();
        $expired = AgentCommand::create([
            'agent_id' => $agent->id, 'type' => 'ping', 'status' => 'queued',
            'expires_at' => now()->subMinute(),
        ]);
        $stuck = AgentCommand::create([
            'agent_id' => $agent->id, 'type' => 'ping', 'status' => 'delivered',
            'timeout_s' => 30, 'attempts' => 3,
            'delivered_at' => now()->subMinutes(20),
            'expires_at' => now()->addMinutes(10),
        ]);
        $stillActive = AgentCommand::create([
            'agent_id' => $agent->id, 'type' => 'ping', 'status' => 'delivered',
            'timeout_s' => 30, 'attempts' => 1,
            'delivered_at' => now()->subSeconds(10),
            'expires_at' => now()->addMinutes(10),
        ]);

        $this->artisan('lanmon:expire-commands')->assertExitCode(0);

        $this->assertSame('expired', $expired->fresh()->status);
        $this->assertSame('timeout', $stuck->fresh()->status);
        $this->assertSame('delivered', $stillActive->fresh()->status);
    }

    public function test_rollup_aggregates_raw_samples_and_keeps_agent_hourly(): void
    {
        $a1 = $this->makeAgent();
        $a2 = $this->makeAgent();
        $hour = now()->utc()->startOfHour()->subHour();

        DB::table('metric_samples')->insert([
            ['agent_id' => $a1->id, 'seq' => 1, 'ts' => $hour->copy()->addMinutes(1), 'metrics' => json_encode(['cpu' => 10, 'mem' => 50])],
            ['agent_id' => $a1->id, 'seq' => 2, 'ts' => $hour->copy()->addMinutes(2), 'metrics' => json_encode(['cpu' => 20, 'mem' => 60])],
            ['agent_id' => $a2->id, 'seq' => 1, 'ts' => $hour->copy()->addMinutes(1), 'metrics' => json_encode(['cpu' => 99])],
        ]);
        // a2 already sent an agent-side hourly rollup for that hour -> must not be overwritten
        DB::table('metric_hourly')->insert([
            'agent_id' => $a2->id, 'hour' => $hour, 'metrics' => json_encode(['cpu' => [5, 10, 15]]),
            'samples' => 360, 'source' => 'agent',
        ]);

        $this->artisan('lanmon:rollup', ['--hours' => 2])->assertExitCode(0);

        $r1 = DB::table('metric_hourly')->where('agent_id', $a1->id)->where('hour', $hour)->first();
        $this->assertNotNull($r1);
        $this->assertSame('server', $r1->source);
        $this->assertSame(2, $r1->samples);
        $this->assertEquals([10, 15, 20], json_decode($r1->metrics, true)['cpu']);

        $r2 = DB::table('metric_hourly')->where('agent_id', $a2->id)->where('hour', $hour)->first();
        $this->assertSame('agent', $r2->source);
        $this->assertSame(360, $r2->samples);

        // Re-running rollup with late samples recomputes server rows while still preserving agent rows
        DB::table('metric_samples')->insert([
            ['agent_id' => $a1->id, 'seq' => 3, 'ts' => $hour->copy()->addMinutes(3), 'metrics' => json_encode(['cpu' => 30, 'mem' => 70])],
            ['agent_id' => $a2->id, 'seq' => 2, 'ts' => $hour->copy()->addMinutes(2), 'metrics' => json_encode(['cpu' => 88])],
        ]);
        $this->artisan('lanmon:rollup', ['--hours' => 2])->assertExitCode(0);

        $r1Again = DB::table('metric_hourly')->where('agent_id', $a1->id)->where('hour', $hour)->first();
        $this->assertSame('server', $r1Again->source);
        $this->assertSame(3, $r1Again->samples);
        $this->assertEquals([10, 20, 30], json_decode($r1Again->metrics, true)['cpu']);

        $r2Again = DB::table('metric_hourly')->where('agent_id', $a2->id)->where('hour', $hour)->first();
        $this->assertSame('agent', $r2Again->source);
        $this->assertSame(360, $r2Again->samples);
        $this->assertEquals([5, 10, 15], json_decode($r2Again->metrics, true)['cpu']);
    }

    public function test_prune_removes_old_rows_and_keeps_recent_rows(): void
    {
        $agent = $this->makeAgent();
        $oldRaw = now()->subDays(config('lanmon.raw_retention_days') + 2);
        $newRaw = now()->subHour();

        DB::table('metric_samples')->insert([
            ['agent_id' => $agent->id, 'seq' => 1, 'ts' => $oldRaw, 'metrics' => json_encode(['cpu' => 1])],
            ['agent_id' => $agent->id, 'seq' => 2, 'ts' => $newRaw, 'metrics' => json_encode(['cpu' => 2])],
        ]);
        DB::table('metric_hourly')->insert([
            ['agent_id' => $agent->id, 'hour' => now()->subDays(400)->startOfHour(), 'metrics' => '{}', 'samples' => 1, 'source' => 'server'],
            ['agent_id' => $agent->id, 'hour' => now()->subDays(2)->startOfHour(), 'metrics' => '{}', 'samples' => 1, 'source' => 'server'],
        ]);

        $this->artisan('lanmon:prune')->assertExitCode(0);

        $this->assertSame(1, DB::table('metric_samples')->where('agent_id', $agent->id)->count());
        $this->assertSame(1, DB::table('metric_hourly')->where('agent_id', $agent->id)->count());
    }

    public function test_prune_removes_old_commands_events_and_resolved_alerts_only(): void
    {
        $agent = $this->makeAgent();
        $old = now()->subDays(120);
        $recent = now()->subDays(2);

        DB::table('agent_commands')->insert([
            ['agent_id' => $agent->id, 'type' => 'ping', 'status' => 'ok', 'created_at' => $old, 'updated_at' => $old],
            ['agent_id' => $agent->id, 'type' => 'ping', 'status' => 'ok', 'created_at' => $recent, 'updated_at' => $recent],
        ]);
        DB::table('agent_events')->insert([
            ['agent_id' => $agent->id, 'type' => 'online', 'created_at' => $old],
            ['agent_id' => $agent->id, 'type' => 'online', 'created_at' => $recent],
        ]);
        $ruleId = DB::table('alert_rules')->insertGetId([
            'name' => 'cpu-high', 'metric' => 'cpu', 'operator' => '>', 'threshold' => 90,
            'for_seconds' => 60, 'severity' => 'warning', 'enabled' => true,
            'created_at' => $old, 'updated_at' => $old,
        ]);
        DB::table('alerts')->insert([
            ['alert_rule_id' => $ruleId, 'agent_id' => $agent->id, 'severity' => 'warning', 'status' => 'resolved', 'summary' => 'old resolved', 'fired_at' => $old, 'resolved_at' => $old, 'created_at' => $old, 'updated_at' => $old],
            ['alert_rule_id' => $ruleId, 'agent_id' => $agent->id, 'severity' => 'warning', 'status' => 'firing', 'summary' => 'old firing', 'fired_at' => $old, 'resolved_at' => null, 'created_at' => $old, 'updated_at' => $old],
            ['alert_rule_id' => $ruleId, 'agent_id' => $agent->id, 'severity' => 'warning', 'status' => 'resolved', 'summary' => 'recent resolved', 'fired_at' => $recent, 'resolved_at' => $recent, 'created_at' => $recent, 'updated_at' => $recent],
        ]);

        $this->artisan('lanmon:prune')->assertExitCode(0);

        $this->assertSame(1, DB::table('agent_commands')->where('agent_id', $agent->id)->count());
        $this->assertSame(1, DB::table('agent_events')->where('agent_id', $agent->id)->count());
        $remainingAlerts = DB::table('alerts')->where('agent_id', $agent->id)->pluck('summary')->all();
        $this->assertEqualsCanonicalizing(['old firing', 'recent resolved'], $remainingAlerts);
    }
}
