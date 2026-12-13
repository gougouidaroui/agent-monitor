<?php

namespace App\Services;

use App\Models\Alert;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class AlertNotifier
{
    public function notify(Alert $alert, string $event): void
    {
        $alert->loadMissing(['rule', 'agent']);
        $payload = [
            'event' => $event, // 'firing' | 'reminder' | 'resolved'
            'alert_id' => $alert->id,
            'severity' => $alert->severity,
            'rule' => $alert->rule?->name,
            'agent' => $alert->agent?->hostname,
            'agent_uuid' => $alert->agent?->uuid,
            'target' => $alert->target ?: $alert->rule?->metric,
            'value' => $alert->trigger_value,
            'summary' => $alert->summary,
            'fired_at' => $alert->fired_at?->toIso8601ZuluString(),
            'resolved_at' => $alert->resolved_at?->toIso8601ZuluString(),
        ];

        $level = $event === 'resolved' ? 'info' : ($alert->severity === 'critical' ? 'critical' : 'warning');
        Log::log($level, "[alert:{$event}] {$alert->summary}", $payload);

        $webhook = config('lanmon.alert_webhook_url');
        if ($webhook) {
            try {
                Http::timeout(5)->post($webhook, $payload)->throw();
            } catch (\Throwable $e) {
                Log::warning('alert webhook failed: '.$e->getMessage(), ['alert_id' => $alert->id]);
            }
        }
    }
}
