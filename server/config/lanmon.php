<?php

return [
    // Check-in pacing (seconds). The agent applies the same min/max as hard limits.
    'default_interval' => (int) env('LANMON_DEFAULT_INTERVAL', 30),
    'min_interval' => (int) env('LANMON_MIN_INTERVAL', 10),
    'max_interval' => (int) env('LANMON_MAX_INTERVAL', 300),
    'watched_interval' => 10,            // while someone views the machine or a command is waiting
    'backlog_min_interval' => 20,        // agent catching up after an outage: steady, not fast
    'watch_ttl' => 120,                  // seconds a "watch" lasts after the last UI ping
    'max_checkins_per_sec' => (int) env('LANMON_MAX_CHECKINS_PER_SEC', 50),

    // Offline detection: last_seen older than max(factor * current_interval, floor)
    'offline_factor' => 3,
    'offline_floor' => 90,

    // Request limits
    'max_samples_per_checkin' => 1000,
    'max_results_per_checkin' => 50,
    'max_decompressed_bytes' => 10 * 1024 * 1024,

    // Commands
    'command_types' => ['ping', 'system_info', 'list_processes', 'list_services', 'disk_usage', 'network_interfaces'],
    'command_default_timeout' => 30,
    'command_default_ttl' => 600,        // queued commands expire after this many seconds
    'command_max_attempts' => 3,

    // History retention
    'raw_retention_days' => (int) env('LANMON_RAW_RETENTION_DAYS', 7),
    'hourly_retention_days' => (int) env('LANMON_HOURLY_RETENTION_DAYS', 365),
    'command_retention_days' => 30,
    'event_retention_days' => 90,
    'alert_retention_days' => 90,

    // Alerts
    'alert_default_cooldown' => (int) env('LANMON_ALERT_COOLDOWN', 300),
    'alert_webhook_url' => env('LANMON_ALERT_WEBHOOK_URL'),

    // Private CA & mTLS
    'ca_dir' => env('LANMON_CA_DIR', storage_path('app/private/ca')),
    'ca_days' => (int) env('LANMON_CA_DAYS', 3650),
    'server_cert_days' => (int) env('LANMON_SERVER_CERT_DAYS', 825),
    'agent_cert_days' => (int) env('LANMON_AGENT_CERT_DAYS', 90),
    'mtls_mode' => env('LANMON_MTLS_MODE', 'off'), // off | optional | required
    'trusted_proxies' => array_filter(array_map('trim', explode(',', (string) env('LANMON_TRUSTED_PROXIES', '127.0.0.1,::1')))),

    // UI API auth (optional shared bearer token; leave unset for local dev)
    'ui_token' => env('LANMON_UI_TOKEN'),
];
