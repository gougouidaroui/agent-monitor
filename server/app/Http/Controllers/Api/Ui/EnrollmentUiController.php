<?php

namespace App\Http\Controllers\Api\Ui;

use App\Http\Controllers\Controller;
use App\Models\AgentCertificate;
use App\Models\EnrollmentToken;
use App\Services\PrivateCa;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class EnrollmentUiController extends Controller
{
    public function index(PrivateCa $ca): JsonResponse
    {
        $caInfo = ['initialized' => $ca->isInitialized()];
        if ($ca->isInitialized()) {
            $parsed = openssl_x509_parse($ca->caCertPem());
            $caInfo += [
                'subject' => $parsed['name'] ?? null,
                'fingerprint' => strtolower((string) openssl_x509_fingerprint($ca->caCertPem(), 'sha256')),
                'expires_at' => isset($parsed['validTo_time_t']) ? gmdate('Y-m-d\TH:i:s\Z', $parsed['validTo_time_t']) : null,
                'active_certs' => AgentCertificate::whereNull('revoked_at')->where('expires_at', '>', now())->count(),
                'revoked_certs' => AgentCertificate::whereNotNull('revoked_at')->count(),
            ];
        }

        $tokens = EnrollmentToken::latest('id')->limit(20)->get([
            'id', 'label', 'uses', 'max_uses', 'expires_at', 'revoked_at', 'created_at',
        ]);

        return response()->json([
            'ca' => $caInfo,
            'mtls_mode' => config('lanmon.mtls_mode'),
            'tokens' => $tokens,
        ]);
    }

    public function issueToken(Request $request): JsonResponse
    {
        $data = $request->validate([
            'label' => ['nullable', 'string', 'max:120'],
            'hours' => ['nullable', 'integer', 'min:0', 'max:8760'],
            'max_uses' => ['nullable', 'integer', 'min:1', 'max:10000'],
        ]);

        $hours = array_key_exists('hours', $data) ? (int) $data['hours'] : 24;
        [$model, $plain] = EnrollmentToken::issue(
            $data['label'] ?? null,
            $hours ?: null,
            isset($data['max_uses']) ? (int) $data['max_uses'] : null,
        );

        return response()->json([
            'token' => $plain,
            'record' => $model->only(['id', 'label', 'uses', 'max_uses', 'expires_at', 'revoked_at', 'created_at']),
        ], 201);
    }

    public function revokeToken(EnrollmentToken $token): JsonResponse
    {
        $token->update(['revoked_at' => now()]);

        return response()->json(['revoked' => true]);
    }
}
