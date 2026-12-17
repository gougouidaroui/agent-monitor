<?php

namespace Tests\Feature;

use App\Models\Agent;
use App\Models\AgentCertificate;
use App\Models\EnrollmentToken;
use App\Services\PrivateCa;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class PrivateCaTest extends TestCase
{
    use RefreshDatabase;

    private string $caDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->caDir = sys_get_temp_dir().'/lanmon_test_ca_'.bin2hex(random_bytes(4));
        config()->set('lanmon.ca_dir', $this->caDir);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->caDir);
        parent::tearDown();
    }

    private function makeCsr(string $cn, int $ecCurve = 1): string
    {
        $key = $ecCurve
            ? openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1'])
            : openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 1024]);
        $csr = openssl_csr_new(['commonName' => $cn], $key, ['digest_alg' => 'sha256']);
        openssl_csr_export($csr, $pem);

        return $pem;
    }

    public function test_ca_init_and_enroll_with_csr_and_cert_renewal(): void
    {
        $this->artisan('lanmon:ca', ['action' => 'init'])->assertExitCode(0);
        $this->artisan('lanmon:ca', ['action' => 'status'])->assertExitCode(0);

        $ca = app(PrivateCa::class);
        $this->assertTrue($ca->isInitialized());

        [, $enr] = EnrollmentToken::issue('mtls');
        $csr = $this->makeCsr('machine-xyz');

        $res = $this->postJson('/api/v1/enroll', [
            'enrollment_token' => $enr,
            'hostname' => 'mtls-box',
            'machine_id' => 'machine-xyz',
            'csr' => $csr,
        ])->assertCreated();

        $res->assertJsonStructure(['agent_id', 'agent_token', 'client_cert', 'ca_cert', 'cert_expires_at']);
        $agent = Agent::where('uuid', $res->json('agent_id'))->firstOrFail();
        $this->assertSame(1, $agent->certificates()->count());

        // Verify signed cert against CA
        $info = $ca->verifyClientCertPem($res->json('client_cert'));
        $this->assertNotNull($info);

        // Renew certificate (CN must match agent_id)
        $this->withToken($res->json('agent_token'))->postJson('/api/v1/cert/renew', [
            'csr' => $this->makeCsr('wrong-cn'),
        ])->assertStatus(422);

        $renewRes = $this->withToken($res->json('agent_token'))->postJson('/api/v1/cert/renew', [
            'csr' => $this->makeCsr($agent->uuid),
        ])->assertOk();
        $renewRes->assertJsonStructure(['client_cert', 'ca_cert', 'cert_expires_at']);
        $this->assertSame(2, $agent->certificates()->count());
        $this->assertSame(2, $agent->certificates()->whereNull('revoked_at')->count());

        // Second renewal revokes the oldest cert so at most 2 remain active (current + previous grace)
        $this->withToken($res->json('agent_token'))->postJson('/api/v1/cert/renew', [
            'csr' => $this->makeCsr($agent->uuid),
        ])->assertOk();
        $this->assertSame(3, $agent->certificates()->count());
        $this->assertSame(2, $agent->certificates()->whereNull('revoked_at')->count());
    }

    public function test_rejects_weak_or_tampered_csr(): void
    {
        app(PrivateCa::class)->init();
        [, $enr] = EnrollmentToken::issue('weak');

        $this->postJson('/api/v1/enroll', [
            'enrollment_token' => $enr,
            'hostname' => 'weak-box',
            'machine_id' => 'mid-weak',
            'csr' => $this->makeCsr('mid-weak', ecCurve: 0), // 1024-bit RSA must be rejected
        ])->assertStatus(422);

        $this->postJson('/api/v1/enroll', [
            'enrollment_token' => $enr,
            'hostname' => 'bad-csr',
            'machine_id' => 'mid-bad',
            'csr' => 'not a csr',
        ])->assertStatus(422);
    }

    public function test_mtls_middleware_enforces_client_cert_and_revocation(): void
    {
        app(PrivateCa::class)->init();
        [, $enr] = EnrollmentToken::issue('mtls-auth');

        $enrolled = $this->postJson('/api/v1/enroll', [
            'enrollment_token' => $enr,
            'hostname' => 'strict-box',
            'machine_id' => 'mid-strict',
            'csr' => $this->makeCsr('mid-strict'),
        ])->assertCreated()->json();

        config()->set('lanmon.mtls_mode', 'required');
        config()->set('lanmon.trusted_proxies', ['127.0.0.1']);

        $payload = [
            'agent_id' => $enrolled['agent_id'],
            'boot_id' => '11111111-1111-4111-8111-111111111111',
            'sent_at' => now()->utc()->format('Y-m-d\TH:i:s\Z'),
            'samples' => [],
            'results' => [],
        ];

        // 1) Missing client cert in required mode -> 401
        $this->withToken($enrolled['agent_token'])
            ->postJson('/api/v1/checkin', $payload)
            ->assertUnauthorized();

        // 2) Valid X-Client-Cert from trusted proxy -> 200 (even without bearer token!)
        $escapedCert = rawurlencode($enrolled['client_cert']);
        $this->withHeaders([
            'X-Client-Verify' => 'SUCCESS',
            'X-Client-Cert' => $escapedCert,
        ])->postJson('/api/v1/checkin', $payload)->assertOk();

        // 3) Spoofed header from untrusted proxy IP (even with spoofed X-Forwarded-For) -> 401
        $this->withServerVariables(['REMOTE_ADDR' => '10.99.99.99'])
            ->withHeaders([
                'X-Forwarded-For' => '127.0.0.1',
                'X-Client-Verify' => 'SUCCESS',
                'X-Client-Cert' => $escapedCert,
            ])->postJson('/api/v1/checkin', $payload)->assertUnauthorized();

        // 3b) Forged X-Client-Fingerprint without X-Client-Cert -> 401
        $fp = AgentCertificate::firstOrFail()->fingerprint_sha256;
        $this->withHeaders([
            'X-Client-Verify' => 'SUCCESS',
            'X-Client-Fingerprint' => $fp,
        ])->postJson('/api/v1/checkin', $payload)->assertUnauthorized();

        // 4) Revoking the agent revokes its certificates -> 401
        $this->artisan('lanmon:agent', ['action' => 'revoke', 'agent' => 'strict-box'])->assertExitCode(0);
        $this->assertSame(0, AgentCertificate::whereNull('revoked_at')->count());
        $this->withHeaders([
            'X-Client-Verify' => 'SUCCESS',
            'X-Client-Cert' => $escapedCert,
        ])->postJson('/api/v1/checkin', $payload)->assertUnauthorized();
    }
}
