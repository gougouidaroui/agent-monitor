<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Agent;
use App\Services\PrivateCa;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CertRenewController extends Controller
{
    public function __invoke(Request $request, PrivateCa $ca): JsonResponse
    {
        if (! $ca->isInitialized()) {
            return response()->json(['message' => 'private CA is not initialized on server'], 503);
        }

        $data = $request->validate([
            'csr' => ['required', 'string', 'max:16384'],
        ]);

        /** @var Agent $agent */
        $agent = $request->attributes->get('agent');
        $subj = @openssl_csr_get_subject($data['csr'], true) ?: [];
        if (($subj['CN'] ?? '') !== $agent->uuid) {
            return response()->json(['message' => 'CSR CN must match agent_id'], 422);
        }

        try {
            $cert = $ca->signAgentCsr($agent, $data['csr']);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $agent->logEvent('cert-renewed', ['serial' => $cert['serial']]);

        return response()->json([
            'client_cert' => $cert['client_cert'],
            'ca_cert' => $cert['ca_cert'],
            'cert_expires_at' => $cert['expires_at'],
        ]);
    }
}
