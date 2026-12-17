<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Agent;
use App\Models\EnrollmentToken;
use App\Services\PrivateCa;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class EnrollController extends Controller
{
    public function __invoke(Request $request, PrivateCa $ca): JsonResponse
    {
        $data = $request->validate([
            'enrollment_token' => ['required', 'string', 'max:128'],
            'hostname' => ['required', 'string', 'max:191'],
            'machine_id' => ['required', 'string', 'max:128'],
            'os' => ['nullable', 'string', 'max:64'],
            'os_version' => ['nullable', 'string', 'max:191'],
            'arch' => ['nullable', 'string', 'max:32'],
            'agent_version' => ['nullable', 'string', 'max:32'],
            'csr' => ['nullable', 'string', 'max:16384'],
        ]);

        if (! empty($data['csr']) && ! $ca->isInitialized()) {
            return response()->json(['message' => 'private CA is not initialized on server'], 503);
        }

        try {
            return Cache::lock('enroll:'.hash('sha256', $data['machine_id']), 10)->block(5, fn () => DB::transaction(function () use ($data, $request, $ca) {
                $token = EnrollmentToken::findUsable($data['enrollment_token'], lock: true);
                if (! $token) {
                    return response()->json(['message' => 'invalid or expired enrollment token'], 401);
                }
                $token->increment('uses');

                $plain = 'agt_'.Str::random(48);
                $attrs = [
                    'token_hash' => hash('sha256', $plain),
                    'enrollment_token_id' => $token->id,
                    'hostname' => $data['hostname'],
                    'os' => $data['os'] ?? null,
                    'os_version' => $data['os_version'] ?? null,
                    'arch' => $data['arch'] ?? null,
                    'agent_version' => $data['agent_version'] ?? null,
                    'ip' => $request->ip(),
                    'status' => 'online',
                    'last_seen_at' => now(),
                ];

                // Same machine enrolling again (reinstall, wiped data dir): keep its history, rotate token & certs
                $agent = Agent::where('machine_id', $data['machine_id'])->whereNull('revoked_at')->lockForUpdate()->first();
                if ($agent) {
                    $maxSeq = (int) DB::table('metric_samples')->where('agent_id', $agent->id)->max('seq');
                    $agent->update($attrs + [
                        'boot_id' => null,
                        'seq_offset' => max((int) $agent->seq_offset, $maxSeq),
                    ]);
                    $agent->certificates()->whereNull('revoked_at')->update(['revoked_at' => now()]);
                    $agent->logEvent('re-enrolled', ['hostname' => $agent->hostname]);
                } else {
                    $agent = Agent::create($attrs + [
                        'uuid' => (string) Str::uuid(),
                        'machine_id' => $data['machine_id'],
                        'current_interval' => config('lanmon.default_interval'),
                    ]);
                    $agent->logEvent('enrolled', ['hostname' => $agent->hostname]);
                }

                $response = [
                    'agent_id' => $agent->uuid,
                    'agent_token' => $plain,
                    'interval' => $agent->current_interval,
                ];

                if (! empty($data['csr'])) {
                    $cert = $ca->signAgentCsr($agent, $data['csr']);
                    $response['client_cert'] = $cert['client_cert'];
                    $response['ca_cert'] = $cert['ca_cert'];
                    $response['cert_expires_at'] = $cert['expires_at'];
                }

                return response()->json($response, 201);
            }));
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }
}
