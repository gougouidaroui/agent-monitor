<?php

namespace App\Console\Commands;

use App\Models\AgentCertificate;
use App\Services\PrivateCa;
use Illuminate\Console\Command;

class CaAdmin extends Command
{
    protected $signature = 'lanmon:ca
        {action : init | server-cert | status}
        {--cn=LanMon Internal CA : Common Name for the root CA}
        {--san=* : SubjectAltName entries for server cert (e.g. DNS:monitor.lan, IP:192.168.1.10)}
        {--force : overwrite existing CA when action=init}';

    protected $description = 'Manage the project-local Private CA and server TLS certificate';

    public function handle(PrivateCa $ca): int
    {
        $action = $this->argument('action');
        $sans = $this->option('san') ?: ['DNS:localhost', 'IP:127.0.0.1'];

        try {
            if ($action === 'init') {
                $res = $ca->init((string) $this->option('cn'), $sans, (bool) $this->option('force'));
                $this->info('Private CA initialized');
                $this->line("  CA cert:     {$res['ca_cert_path']} ({$res['ca_fingerprint']})");
                $this->line("  Server cert: {$res['server_cert_path']} ({$res['server_fingerprint']})");

                return self::SUCCESS;
            }

            if ($action === 'server-cert') {
                $res = $ca->issueServerCert($sans);
                $this->info("Server cert issued: {$res['cert_path']} ({$res['fingerprint']})");

                return self::SUCCESS;
            }

            if ($action === 'status') {
                if (! $ca->isInitialized()) {
                    $this->warn("CA not initialized (dir: {$ca->dir()})");

                    return self::SUCCESS;
                }
                $caParsed = openssl_x509_parse($ca->caCertPem());
                $srvParsed = is_file($ca->serverCertPath()) ? openssl_x509_parse((string) file_get_contents($ca->serverCertPath())) : null;
                $active = AgentCertificate::whereNull('revoked_at')->where('expires_at', '>', now())->count();
                $revoked = AgentCertificate::whereNotNull('revoked_at')->count();
                $this->line("CA dir:      {$ca->dir()}");
                $this->line('CA subject:  '.($caParsed['name'] ?? '-').' (expires '.gmdate('Y-m-d', $caParsed['validTo_time_t']).')');
                if ($srvParsed) {
                    $this->line('Server cert: '.($srvParsed['extensions']['subjectAltName'] ?? '-').' (expires '.gmdate('Y-m-d', $srvParsed['validTo_time_t']).')');
                }
                $this->line("Agent certs: {$active} active, {$revoked} revoked");

                return self::SUCCESS;
            }
        } catch (\Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->error("unknown action: {$action}");

        return self::FAILURE;
    }
}
