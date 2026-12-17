<?php

namespace Tests\Feature;

use App\Models\Agent;
use App\Models\EnrollmentToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EnrollTest extends TestCase
{
    use RefreshDatabase;

    public function test_enrolls_new_agent_and_stores_only_token_hashes(): void
    {
        [$token, $plain] = EnrollmentToken::issue('workstations', hours: 24, maxUses: 2);

        $res = $this->postJson('/api/v1/enroll', [
            'enrollment_token' => $plain,
            'hostname' => 'ws-01',
            'machine_id' => 'mid-111',
            'os' => 'Linux',
            'os_version' => '6.12',
            'arch' => 'x86_64',
            'agent_version' => '0.1.0',
        ]);

        $res->assertCreated()->assertJsonStructure(['agent_id', 'agent_token', 'interval']);
        $agent = Agent::where('uuid', $res->json('agent_id'))->firstOrFail();

        $this->assertSame('ws-01', $agent->hostname);
        $this->assertSame(hash('sha256', $res->json('agent_token')), $agent->token_hash);
        $this->assertSame(1, $token->fresh()->uses);
        $this->assertDatabaseHas('agent_events', ['agent_id' => $agent->id, 'type' => 'enrolled']);
    }

    public function test_rejects_invalid_expired_revoked_and_exhausted_tokens(): void
    {
        $payload = ['hostname' => 'ws-02', 'machine_id' => 'mid-222'];

        $this->postJson('/api/v1/enroll', $payload + ['enrollment_token' => 'bogus'])->assertUnauthorized();

        [, $expired] = EnrollmentToken::issue('expired', hours: 1);
        EnrollmentToken::where('label', 'expired')->update(['expires_at' => now()->subMinute()]);
        $this->postJson('/api/v1/enroll', $payload + ['enrollment_token' => $expired])->assertUnauthorized();

        [, $revoked] = EnrollmentToken::issue('revoked', hours: 1);
        EnrollmentToken::where('label', 'revoked')->update(['revoked_at' => now()]);
        $this->postJson('/api/v1/enroll', $payload + ['enrollment_token' => $revoked])->assertUnauthorized();

        [, $oneUse] = EnrollmentToken::issue('once', hours: 1, maxUses: 1);
        $this->postJson('/api/v1/enroll', $payload + ['enrollment_token' => $oneUse])->assertCreated();
        $this->postJson('/api/v1/enroll', ['hostname' => 'ws-03', 'machine_id' => 'mid-333', 'enrollment_token' => $oneUse])
            ->assertUnauthorized();
    }

    public function test_reenrolling_same_machine_keeps_uuid_and_rotates_token(): void
    {
        [, $plain] = EnrollmentToken::issue('re', hours: 1);

        $first = $this->postJson('/api/v1/enroll', [
            'enrollment_token' => $plain,
            'hostname' => 'box-a',
            'machine_id' => 'mid-same',
        ])->assertCreated()->json();

        $second = $this->postJson('/api/v1/enroll', [
            'enrollment_token' => $plain,
            'hostname' => 'box-a-renamed',
            'machine_id' => 'mid-same',
        ])->assertCreated()->json();

        $this->assertSame($first['agent_id'], $second['agent_id']);
        $this->assertNotSame($first['agent_token'], $second['agent_token']);
        $this->assertSame(1, Agent::where('machine_id', 'mid-same')->count());
        $this->assertNull(Agent::findByToken($first['agent_token']));
        $this->assertNotNull(Agent::findByToken($second['agent_token']));
    }

    public function test_token_uses_rolls_back_when_csr_signing_fails(): void
    {
        $caDir = sys_get_temp_dir().'/lanmon_uninit_ca_'.bin2hex(random_bytes(4));
        config()->set('lanmon.ca_dir', $caDir);
        [$token, $plain] = EnrollmentToken::issue('rollback', hours: 1, maxUses: 1);

        $this->postJson('/api/v1/enroll', [
            'enrollment_token' => $plain,
            'hostname' => 'ws-fail',
            'machine_id' => 'mid-fail',
            'csr' => '-----BEGIN CERTIFICATE REQUEST-----dummy-----END CERTIFICATE REQUEST-----',
        ])->assertStatus(503);

        $this->assertSame(0, $token->fresh()->uses);
        $this->assertSame(0, Agent::where('machine_id', 'mid-fail')->count());
    }
}
