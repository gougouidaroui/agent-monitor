<?php

namespace Tests\Feature;

use App\Models\Agent;
use App\Models\AgentCommand;
use App\Models\EnrollmentToken;
use App\Services\IntervalPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class CheckinTest extends TestCase
{
    use RefreshDatabase;

    private function makeAgent(array $overrides = []): array
    {
        [, $enr] = EnrollmentToken::issue('test');
        $res = $this->postJson('/api/v1/enroll', [
            'enrollment_token' => $enr,
            'hostname' => 'node-1',
            'machine_id' => 'mid-'.Str::random(8),
        ])->assertCreated()->json();

        $agent = Agent::where('uuid', $res['agent_id'])->firstOrFail();
        if ($overrides) {
            $agent->update($overrides);
        }

        return [$agent->fresh(), $res['agent_token']];
    }

    private function checkinPayload(Agent $agent, array $extra = []): array
    {
        return array_merge([
            'agent_id' => $agent->uuid,
            'boot_id' => '11111111-1111-4111-8111-111111111111',
            'agent_version' => '0.1.0',
            'sent_at' => now()->utc()->format('Y-m-d\TH:i:s\Z'),
            'backlog' => 0,
            'config_version' => 1,
            'samples' => [],
            'results' => [],
        ], $extra);
    }

    public function test_auth_checks_and_agent_id_mismatch(): void
    {
        [$agent, $token] = $this->makeAgent();
        $body = $this->checkinPayload($agent);

        $this->postJson('/api/v1/checkin', $body)->assertUnauthorized();
        $this->withToken('wrong')->postJson('/api/v1/checkin', $body)->assertUnauthorized();

        $mismatch = $body;
        $mismatch['agent_id'] = (string) Str::uuid();
        $this->withToken($token)->postJson('/api/v1/checkin', $mismatch)->assertForbidden();

        $agent->update(['revoked_at' => now()]);
        $this->withToken($token)->postJson('/api/v1/checkin', $body)->assertUnauthorized();
    }

    public function test_stores_raw_and_hourly_samples_and_deduplicates_retries(): void
    {
        [$agent, $token] = $this->makeAgent();
        $t1 = now()->subMinutes(2)->utc()->format('Y-m-d\TH:i:s\Z');
        $t2 = now()->subMinute()->utc()->format('Y-m-d\TH:i:s\Z');
        $th = now()->subHours(3)->startOfHour()->utc()->format('Y-m-d\TH:i:s\Z');

        $body = $this->checkinPayload($agent, [
            'samples' => [
                ['seq' => 1, 'ts' => $t1, 'kind' => 'raw', 'm' => ['cpu' => 11.5, 'mem' => 40.0]],
                ['seq' => 2, 'ts' => $t2, 'kind' => 'raw', 'm' => ['cpu' => 22.0, 'mem' => 41.0]],
                ['seq' => 3, 'ts' => $th, 'kind' => 'hourly', 'm' => ['cpu' => [5.0, 12.0, 30.0], '_n' => 360]],
            ],
        ]);

        $this->withToken($token)->postJson('/api/v1/checkin', $body)
            ->assertOk()
            ->assertJsonPath('stored', 3);

        // Simulated retry after dropped 200: must succeed without duplicating
        $this->withToken($token)->postJson('/api/v1/checkin', $body)
            ->assertOk()
            ->assertJsonPath('stored', 3);

        $this->assertSame(2, DB::table('metric_samples')->where('agent_id', $agent->id)->count());
        $this->assertSame(1, DB::table('metric_hourly')->where('agent_id', $agent->id)->count());
        $this->assertSame(360, DB::table('metric_hourly')->where('agent_id', $agent->id)->value('samples'));
        $this->assertSame(22.0, (float) $agent->fresh()->last_metrics['cpu']);
    }

    public function test_accepts_gzip_requests_including_large_batches_and_rejects_bad_gzip(): void
    {
        [$agent, $token] = $this->makeAgent();
        $samples = [];
        for ($i = 1; $i <= 500; $i++) {
            $samples[] = [
                'seq' => $i,
                'ts' => now()->subSeconds(500 - $i)->utc()->format('Y-m-d\TH:i:s\Z'),
                'kind' => 'raw',
                'm' => ['cpu' => $i % 100, 'mem' => 55.2, 'pad' => str_repeat('x', 180)],
            ];
        }
        $gz = gzencode(json_encode($this->checkinPayload($agent, ['samples' => $samples])));
        $this->assertGreaterThan(1024, strlen($gz));

        $this->call('POST', '/api/v1/checkin', [], [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer '.$token,
            'HTTP_ACCEPT' => 'application/json',
            'CONTENT_TYPE' => 'application/json',
            'HTTP_CONTENT_ENCODING' => 'gzip',
        ], $gz)->assertOk()->assertJsonPath('stored', 500);

        $this->assertSame(500, DB::table('metric_samples')->where('agent_id', $agent->id)->count());

        // Corrupt gzip -> 400
        $this->call('POST', '/api/v1/checkin', [], [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer '.$token,
            'HTTP_ACCEPT' => 'application/json',
            'CONTENT_TYPE' => 'application/json',
            'HTTP_CONTENT_ENCODING' => 'gzip',
        ], 'not-valid-gzip')->assertStatus(400);

        // Oversized zip bomb -> 413
        config()->set('lanmon.max_decompressed_bytes', 256);
        $big = gzencode(json_encode(['pad' => str_repeat('a', 1024)]));
        $this->call('POST', '/api/v1/checkin', [], [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer '.$token,
            'HTTP_ACCEPT' => 'application/json',
            'CONTENT_TYPE' => 'application/json',
            'HTTP_CONTENT_ENCODING' => 'gzip',
        ], $big)->assertStatus(413);
    }

    public function test_config_sync_and_reboot_and_recovery_events(): void
    {
        [$agent, $token] = $this->makeAgent([
            'status' => 'offline',
            'boot_id' => '00000000-0000-4000-8000-000000000000',
            'last_seen_at' => now()->subMinutes(10),
            'config_version' => 2,
            'config' => ['sample_interval' => 5],
        ]);

        $res = $this->withToken($token)->postJson('/api/v1/checkin', $this->checkinPayload($agent, [
            'config_version' => 1,
        ]))->assertOk();

        $res->assertJsonPath('config_version', 2)
            ->assertJsonPath('config.sample_interval', 5);

        $this->assertDatabaseHas('agent_events', ['agent_id' => $agent->id, 'type' => 'online']);
        $this->assertDatabaseHas('agent_events', ['agent_id' => $agent->id, 'type' => 'restarted']);

        // Next check-in with matching config_version gets config: null
        $this->withToken($token)->postJson('/api/v1/checkin', $this->checkinPayload($agent, [
            'config_version' => 2,
        ]))->assertOk()->assertJsonPath('config', null);
    }

    public function test_command_delivery_redelivery_and_completion(): void
    {
        [$agent, $token] = $this->makeAgent();
        $cmd = AgentCommand::queue($agent, 'list_processes', ['top' => 10], timeout: 30, ttl: 600);

        // First check-in picks it up
        $r1 = $this->withToken($token)->postJson('/api/v1/checkin', $this->checkinPayload($agent))
            ->assertOk();
        $r1->assertJsonCount(1, 'commands')
            ->assertJsonPath('commands.0.id', $cmd->id)
            ->assertJsonPath('commands.0.type', 'list_processes')
            ->assertJsonPath('next_interval', 10); // pending command drops interval to watched_interval
        $this->assertSame('delivered', $cmd->fresh()->status);

        // Immediate second check-in must NOT redeliver it while still within timeout + grace
        $this->withToken($token)->postJson('/api/v1/checkin', $this->checkinPayload($agent))
            ->assertOk()->assertJsonCount(0, 'commands');

        // Simulate lost delivery past timeout + 2 * interval
        $cmd->update(['delivered_at' => now()->subSeconds(120)]);
        $this->withToken($token)->postJson('/api/v1/checkin', $this->checkinPayload($agent))
            ->assertOk()->assertJsonCount(1, 'commands');
        $this->assertSame(2, $cmd->fresh()->attempts);

        // Agent returns result -> command marked ok, interval goes back to default 30
        $r4 = $this->withToken($token)->postJson('/api/v1/checkin', $this->checkinPayload($agent, [
            'results' => [[
                'command_id' => $cmd->id,
                'status' => 'ok',
                'finished_at' => now()->utc()->format('Y-m-d\TH:i:s\Z'),
                'data' => ['processes' => [['pid' => 1, 'name' => 'init']]],
            ]],
        ]))->assertOk();

        $r4->assertJsonPath('next_interval', 30);
        $cmd->refresh();
        $this->assertSame('ok', $cmd->status);
        $this->assertSame('init', $cmd->result['processes'][0]['name']);
    }

    public function test_command_result_from_another_agent_is_ignored(): void
    {
        [$agentA] = $this->makeAgent();
        [$agentB, $tokenB] = $this->makeAgent();
        $cmd = AgentCommand::queue($agentA, 'ping', [], timeout: 30, ttl: 600);
        $cmd->update(['status' => 'delivered', 'delivered_at' => now()]);

        $this->withToken($tokenB)->postJson('/api/v1/checkin', $this->checkinPayload($agentB, [
            'results' => [[
                'command_id' => $cmd->id,
                'status' => 'ok',
                'finished_at' => now()->utc()->format('Y-m-d\TH:i:s\Z'),
                'data' => ['spoofed' => true],
            ]],
        ]))->assertOk();

        $this->assertSame('delivered', $cmd->fresh()->status);
        $this->assertNull($cmd->fresh()->result);
    }

    public function test_interval_policy_watch_backlog_and_overload(): void
    {
        [$agent, $token] = $this->makeAgent(['base_interval' => 12]);

        // Backlog pushes interval up to backlog_min_interval (20)
        $this->withToken($token)->postJson('/api/v1/checkin', $this->checkinPayload($agent, [
            'backlog' => 200,
        ]))->assertOk()->assertJsonPath('next_interval', 20);

        // Watching drops it to watched_interval (10)
        $agent->watch();
        $this->withToken($token)->postJson('/api/v1/checkin', $this->checkinPayload($agent, [
            'backlog' => 200,
        ]))->assertOk()->assertJsonPath('next_interval', 10);

        // Load shedding scales interval proportionally when previous minute exceeded max_checkins_per_sec
        config()->set('lanmon.max_checkins_per_sec', 10);
        Cache::put('checkins:'.now()->subMinute()->format('YmdHi'), 60 * 30, 180); // 30 req/s = 3x limit
        $policy = app(IntervalPolicy::class);
        $this->assertSame(30, $policy->for($agent->fresh(), 0, false)); // 10 (watched) * 3
    }

    public function test_reenrolled_host_preserves_new_metric_samples_and_deduplicates_retries(): void
    {
        $machineId = 'mid-reenroll-'.Str::random(6);
        [, $enr1] = EnrollmentToken::issue('initial');
        $res1 = $this->postJson('/api/v1/enroll', [
            'enrollment_token' => $enr1,
            'hostname' => 'node-reenroll',
            'machine_id' => $machineId,
        ])->assertCreated()->json();

        $agent = Agent::where('uuid', $res1['agent_id'])->firstOrFail();

        $this->withToken($res1['agent_token'])->postJson('/api/v1/checkin', $this->checkinPayload($agent, [
            'samples' => [
                ['seq' => 1, 'ts' => now()->subMinutes(10)->utc()->format('Y-m-d\TH:i:s\Z'), 'kind' => 'raw', 'm' => ['cpu' => 11.0]],
                ['seq' => 2, 'ts' => now()->subMinutes(9)->utc()->format('Y-m-d\TH:i:s\Z'), 'kind' => 'raw', 'm' => ['cpu' => 12.0]],
            ],
        ]))->assertOk();

        // Host is wiped/reinstalled and re-enrolls with same machine_id; local agent outbox resets seq to 1
        [, $enr2] = EnrollmentToken::issue('reenroll');
        $res2 = $this->postJson('/api/v1/enroll', [
            'enrollment_token' => $enr2,
            'hostname' => 'node-reenroll',
            'machine_id' => $machineId,
        ])->assertCreated()->json();

        $this->assertSame($res1['agent_id'], $res2['agent_id']);

        $postReenrollBody = $this->checkinPayload($agent, [
            'samples' => [
                ['seq' => 1, 'ts' => now()->subMinutes(2)->utc()->format('Y-m-d\TH:i:s\Z'), 'kind' => 'raw', 'm' => ['cpu' => 81.0]],
                ['seq' => 2, 'ts' => now()->subMinute()->utc()->format('Y-m-d\TH:i:s\Z'), 'kind' => 'raw', 'm' => ['cpu' => 82.0]],
            ],
        ]);

        $this->withToken($res2['agent_token'])->postJson('/api/v1/checkin', $postReenrollBody)->assertOk();
        // Retrying the same post-reenroll batch must still deduplicate
        $this->withToken($res2['agent_token'])->postJson('/api/v1/checkin', $postReenrollBody)->assertOk();

        $this->assertSame(82.0, (float) $agent->fresh()->last_metrics['cpu']);
        $this->assertSame(4, DB::table('metric_samples')->where('agent_id', $agent->id)->count());
    }
}
