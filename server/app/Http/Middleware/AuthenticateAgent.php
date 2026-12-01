<?php

namespace App\Http\Middleware;

use App\Models\Agent;
use App\Models\AgentCertificate;
use App\Services\PrivateCa;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Authenticates an agent via bearer token and/or mTLS client certificate headers forwarded by a trusted TLS proxy.
 */
class AuthenticateAgent
{
    public function __construct(private PrivateCa $ca) {}

    public function handle(Request $request, Closure $next): Response
    {
        $mode = (string) config('lanmon.mtls_mode', 'off');
        $certAgent = null;
        $certAttempted = false;

        if ($mode !== 'off' && $this->fromTrustedProxy($request)) {
            $verify = $request->headers->get('X-Client-Verify');
            $rawCert = $request->headers->get('X-Client-Cert');
            $rawFp = $request->headers->get('X-Client-Fingerprint');

            if ($verify !== null && $verify !== 'NONE' && $verify !== 'SUCCESS') {
                return response()->json(['message' => 'client certificate verification failed'], 401);
            }

            if ($rawCert !== null && $rawCert !== '') {
                $certAttempted = true;
                $info = $this->ca->verifyClientCertPem(urldecode($rawCert));
                if (! $info) {
                    return response()->json(['message' => 'invalid or expired client certificate'], 401);
                }
                $certAgent = $this->agentFromFingerprint($info['fingerprint']);
                if (! $certAgent) {
                    return response()->json(['message' => 'unknown or revoked client certificate'], 401);
                }
            } elseif ($rawFp !== null && $rawFp !== '' && $verify === 'SUCCESS') {
                $certAttempted = true;
                $certAgent = $this->agentFromFingerprint(strtolower($rawFp));
                if (! $certAgent) {
                    return response()->json(['message' => 'unknown or revoked client certificate'], 401);
                }
            }
        }

        if ($mode === 'required' && ! $certAttempted) {
            return response()->json(['message' => 'client certificate required'], 401);
        }

        $token = $request->bearerToken();
        $tokenAgent = $token ? Agent::findByToken($token) : null;

        if ($certAgent !== null) {
            if ($token && (! $tokenAgent || $tokenAgent->id !== $certAgent->id)) {
                return response()->json(['message' => 'token does not match client certificate'], 403);
            }
            $agent = $certAgent;
        } else {
            if (! $tokenAgent) {
                return response()->json(['message' => 'unauthenticated'], 401);
            }
            $agent = $tokenAgent;
        }

        $claimed = $request->input('agent_id');
        if ($claimed !== null && $claimed !== $agent->uuid) {
            return response()->json(['message' => 'agent_id does not match credentials'], 403);
        }

        $request->attributes->set('agent', $agent);

        return $next($request);
    }

    private function fromTrustedProxy(Request $request): bool
    {
        $trusted = (array) config('lanmon.trusted_proxies', []);

        return in_array('*', $trusted, true) || in_array((string) $request->ip(), $trusted, true);
    }

    private function agentFromFingerprint(string $fingerprint): ?Agent
    {
        $cert = AgentCertificate::where('fingerprint', $fingerprint)->with('agent')->first();
        if (! $cert || ! $cert->isActive() || ! $cert->agent || $cert->agent->revoked_at !== null) {
            return null;
        }

        return $cert->agent;
    }
}
