<?php

namespace Tests\Feature;

use App\Models\Agent;
use App\Models\Alert;
use App\Models\AlertRule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class UiApiTest extends TestCase
{
    use RefreshDatabase;

    private function makeAgent(array $attrs = []): Agent
    {
        return Agent::create(array_merge([
            'uuid' => (string) Str::uuid(),
            'token_hash' => hash('sha256', Str::random(32)),
            'hostname' => 'ws-lab-01',
            'machine_id' => 'mid-'.Str::random(8),
            'os' => 'Linux',
            'ip' => '192.168.10.21',
            'status' => 'online',
            'current_interval' => 30,
            'last_seen_at' => now(),
            'last_metrics' => ['cpu' => 24.5, 'mem' => 58.1, 'disk./' => 64.0],
            'last_metrics_at' => now(),
        ], $attrs));
    }

    public function test_agents_list_detail_watch_metrics_and_command_queue(): void
    {
        $agent = $this->makeAgent();
        DB::table('metric_samples')->insert([
            'agent_id' => $agent->id,
            'seq' => 1,
            'ts' => now()->subMinutes(5)->utc()->format('Y-m-d H:i:s'),
            'metrics' => json_encode(['cpu' => 21.0, 'mem' => 55.0]),
        ]);

        $this->getJson('/api/ui/agents')
            ->assertOk()
            ->assertJsonPath('summary.total', 1)
            ->assertJsonPath('summary.online', 1)
            ->assertJsonPath('agents.0.hostname', 'ws-lab-01');

        $this->postJson("/api/ui/agents/{$agent->id}/watch")
            ->assertOk()
            ->assertJsonPath('watched', true);
        $this->assertTrue($agent->isWatched());

        $this->getJson("/api/ui/agents/{$agent->id}")
            ->assertOk()
            ->assertJsonPath('agent.hostname', 'ws-lab-01');

        $this->getJson("/api/ui/agents/{$agent->id}/metrics?range=1h")
            ->assertOk()
            ->assertJsonPath('kind', 'raw')
            ->assertJsonCount(1, 'points');

        $this->postJson("/api/ui/agents/{$agent->id}/commands", ['type' => 'list_processes', 'args' => ['top' => 10]])
            ->assertCreated()
            ->assertJsonPath('command.type', 'list_processes');

        $this->postJson("/api/ui/agents/{$agent->id}/commands", ['type' => 'rm -rf /'])
            ->assertStatus(422);
    }

    public function test_rules_alerts_and_enrollment_tokens_via_ui_api(): void
    {
        $agent = $this->makeAgent();

        $rule = $this->postJson('/api/ui/rules', [
            'name' => 'High CPU',
            'metric' => 'cpu',
            'operator' => '>',
            'threshold' => 85,
            'recover_threshold' => 75,
            'for_seconds' => 60,
            'cooldown_seconds' => 300,
            'severity' => 'critical',
        ])->assertCreated()->json('rule');

        $alert = Alert::create([
            'alert_rule_id' => $rule['id'],
            'agent_id' => $agent->id,
            'target' => '',
            'severity' => 'critical',
            'status' => 'firing',
            'trigger_value' => 92,
            'peak_value' => 92,
            'summary' => 'ws-lab-01: cpu = 92 (> 85)',
            'fired_at' => now(),
        ]);

        $this->getJson('/api/ui/alerts')
            ->assertOk()
            ->assertJsonCount(1, 'alerts')
            ->assertJsonCount(1, 'rules');

        $this->postJson("/api/ui/alerts/{$alert->id}/ack")
            ->assertOk()
            ->assertJsonPath('alert.acknowledged_by', 'operator');

        $this->patchJson("/api/ui/rules/{$rule['id']}", ['enabled' => false])
            ->assertOk()
            ->assertJsonPath('rule.enabled', false);

        $this->deleteJson("/api/ui/rules/{$rule['id']}")->assertOk();
        $this->assertSame(0, AlertRule::count());

        $tok = $this->postJson('/api/ui/enrollment/tokens', ['label' => 'office', 'hours' => 12, 'max_uses' => 5])
            ->assertCreated()
            ->json();
        $this->assertStringStartsWith('enr_', $tok['token']);

        $this->getJson('/api/ui/enrollment')
            ->assertOk()
            ->assertJsonCount(1, 'tokens');

        $this->postJson("/api/ui/enrollment/tokens/{$tok['record']['id']}/revoke")->assertOk();
    }
}
