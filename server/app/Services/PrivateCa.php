<?php

namespace App\Services;

use App\Models\Agent;
use App\Models\AgentCertificate;
use Illuminate\Support\Carbon;
use RuntimeException;

/**
 * Project-local Private CA implemented with PHP's OpenSSL extension.
 * All keys and certificates live under config('lanmon.ca_dir') (never in /etc or $HOME).
 */
class PrivateCa
{
    public function dir(): string
    {
        return rtrim((string) config('lanmon.ca_dir'), '/');
    }

    public function caCertPath(): string
    {
        return $this->dir().'/ca.crt';
    }

    public function caKeyPath(): string
    {
        return $this->dir().'/ca.key';
    }

    public function serverCertPath(): string
    {
        return $this->dir().'/server.crt';
    }

    public function serverKeyPath(): string
    {
        return $this->dir().'/server.key';
    }

    public function isInitialized(): bool
    {
        return is_file($this->caCertPath()) && is_file($this->caKeyPath());
    }

    public function caCertPem(): string
    {
        if (! $this->isInitialized()) {
            throw new RuntimeException('Private CA is not initialized');
        }

        return (string) file_get_contents($this->caCertPath());
    }

    /** Initialize the root CA and a default server certificate. */
    public function init(string $commonName = 'LanMon Internal CA', array $serverSans = ['DNS:localhost', 'IP:127.0.0.1'], bool $force = false): array
    {
        if ($this->isInitialized() && ! $force) {
            throw new RuntimeException('CA already exists (pass force=true to overwrite)');
        }

        $dir = $this->dir();
        if (! is_dir($dir)) {
            mkdir($dir, 0700, true);
        }

        $caKey = $this->newEcKey();
        $cfg = $this->writeOpensslConfig();
        try {
            $csr = openssl_csr_new(['commonName' => $commonName], $caKey, ['config' => $cfg, 'digest_alg' => 'sha256']);
            if (! $csr) {
                throw new RuntimeException('failed to create CA CSR: '.$this->osslError());
            }
            $serial = $this->nextSerial();
            $caCert = openssl_csr_sign($csr, null, $caKey, (int) config('lanmon.ca_days', 3650), [
                'config' => $cfg,
                'x509_extensions' => 'v3_ca',
                'digest_alg' => 'sha256',
            ], $serial);
            if (! $caCert) {
                throw new RuntimeException('failed to self-sign CA cert: '.$this->osslError());
            }

            openssl_x509_export($caCert, $caPem);
            openssl_pkey_export($caKey, $keyPem);
            $this->writeAtomic($this->caCertPath(), $caPem, 0644);
            $this->writeAtomic($this->caKeyPath(), $keyPem, 0600);
        } finally {
            @unlink($cfg);
        }

        $server = $this->issueServerCert($serverSans);

        return [
            'ca_cert_path' => $this->caCertPath(),
            'ca_fingerprint' => strtolower((string) openssl_x509_fingerprint($caPem, 'sha256')),
            'server_cert_path' => $server['cert_path'],
            'server_fingerprint' => $server['fingerprint'],
        ];
    }

    /** Issue (or reissue) the server TLS certificate signed by the Private CA. */
    public function issueServerCert(array $sans = ['DNS:localhost', 'IP:127.0.0.1'], ?int $days = null): array
    {
        [$caCert, $caKey] = $this->loadCa();
        $srvKey = $this->newEcKey();
        $cn = $this->firstCnFromSans($sans);
        $cfg = $this->writeOpensslConfig($sans);
        try {
            $csr = openssl_csr_new(['commonName' => $cn], $srvKey, ['config' => $cfg, 'digest_alg' => 'sha256']);
            if (! $csr) {
                throw new RuntimeException('failed to create server CSR: '.$this->osslError());
            }
            $cert = openssl_csr_sign($csr, $caCert, $caKey, $days ?? (int) config('lanmon.server_cert_days', 825), [
                'config' => $cfg,
                'x509_extensions' => 'v3_server',
                'digest_alg' => 'sha256',
            ], $this->nextSerial());
            if (! $cert) {
                throw new RuntimeException('failed to sign server cert: '.$this->osslError());
            }

            openssl_x509_export($cert, $certPem);
            openssl_pkey_export($srvKey, $keyPem);
            $this->writeAtomic($this->serverCertPath(), $certPem, 0644);
            $this->writeAtomic($this->serverKeyPath(), $keyPem, 0600);

            return [
                'cert_path' => $this->serverCertPath(),
                'key_path' => $this->serverKeyPath(),
                'fingerprint' => strtolower((string) openssl_x509_fingerprint($certPem, 'sha256')),
            ];
        } finally {
            @unlink($cfg);
        }
    }

    /** Validate an agent's PEM CSR, sign a clientAuth cert, and persist it in agent_certificates. */
    public function signAgentCsr(Agent $agent, string $csrPem, ?int $days = null): array
    {
        $pub = @openssl_csr_get_public_key($csrPem);
        if (! $pub) {
            throw new \InvalidArgumentException('invalid CSR');
        }
        $details = openssl_pkey_get_details($pub) ?: [];
        $type = $details['type'] ?? -1;
        $bits = (int) ($details['bits'] ?? 0);
        $strong = ($type === OPENSSL_KEYTYPE_EC && $bits >= 256)
            || ($type === OPENSSL_KEYTYPE_RSA && $bits >= 2048);
        if (! $strong) {
            throw new \InvalidArgumentException('CSR key must be EC >= 256 bits or RSA >= 2048 bits');
        }

        $subj = openssl_csr_get_subject($csrPem, true) ?: [];
        $cn = $subj['CN'] ?? '';
        if (! is_string($cn) || $cn === '') {
            throw new \InvalidArgumentException('CSR must include a single Common Name (CN)');
        }

        [$caCert, $caKey, $caPem] = $this->loadCa();
        $serial = $this->nextSerial();
        $days ??= (int) config('lanmon.agent_cert_days', 90);
        $cfg = $this->writeOpensslConfig();
        try {
            $cert = @openssl_csr_sign($csrPem, $caCert, $caKey, $days, [
                'config' => $cfg,
                'x509_extensions' => 'v3_client',
                'digest_alg' => 'sha256',
            ], $serial);
            if (! $cert) {
                throw new \InvalidArgumentException('failed to sign CSR: '.$this->osslError());
            }
            openssl_x509_export($cert, $certPem);
        } finally {
            @unlink($cfg);
        }

        $parsed = openssl_x509_parse($certPem);
        $fingerprint = strtolower((string) openssl_x509_fingerprint($certPem, 'sha256'));
        $issuedAt = Carbon::createFromTimestampUTC((int) $parsed['validFrom_time_t']);
        $expiresAt = Carbon::createFromTimestampUTC((int) $parsed['validTo_time_t']);

        AgentCertificate::create([
            'agent_id' => $agent->id,
            'serial' => (string) ($parsed['serialNumberHex'] ?? dechex($serial)),
            'fingerprint' => $fingerprint,
            'subject' => (string) ($parsed['name'] ?? "/CN={$cn}"),
            'issued_at' => $issuedAt,
            'expires_at' => $expiresAt,
        ]);

        return [
            'client_cert' => $certPem,
            'ca_cert' => $caPem,
            'fingerprint' => $fingerprint,
            'serial' => (string) ($parsed['serialNumberHex'] ?? dechex($serial)),
            'expires_at' => $expiresAt->toIso8601ZuluString(),
        ];
    }

    /** Verify a client certificate PEM against our CA and return its metadata, or null if invalid/expired. */
    public function verifyClientCertPem(string $pem): ?array
    {
        if (! $this->isInitialized()) {
            return null;
        }
        $cert = @openssl_x509_read($pem);
        if (! $cert) {
            return null;
        }
        $caPub = openssl_pkey_get_public($this->caCertPem());
        if (! $caPub || openssl_x509_verify($cert, $caPub) !== 1) {
            return null;
        }
        $parsed = openssl_x509_parse($cert);
        if (! $parsed) {
            return null;
        }
        $now = time();
        if ($now < ($parsed['validFrom_time_t'] ?? 0) || $now > ($parsed['validTo_time_t'] ?? 0)) {
            return null;
        }

        return [
            'fingerprint' => strtolower((string) openssl_x509_fingerprint($cert, 'sha256')),
            'serial' => (string) ($parsed['serialNumberHex'] ?? ''),
            'cn' => (string) ($parsed['subject']['CN'] ?? ''),
        ];
    }

    private function loadCa(): array
    {
        if (! $this->isInitialized()) {
            throw new RuntimeException('Private CA is not initialized (run: php artisan lanmon:ca init)');
        }
        $caPem = (string) file_get_contents($this->caCertPath());
        $keyPem = (string) file_get_contents($this->caKeyPath());
        $cert = openssl_x509_read($caPem);
        $key = openssl_pkey_get_private($keyPem);
        if (! $cert || ! $key) {
            throw new RuntimeException('failed to load CA certificate or private key');
        }

        return [$cert, $key, $caPem];
    }

    private function newEcKey(): \OpenSSLAsymmetricKey
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        if (! $key) {
            throw new RuntimeException('failed to generate ECDSA key: '.$this->osslError());
        }

        return $key;
    }

    private function nextSerial(): int
    {
        $file = $this->dir().'/serial';
        if (! is_dir($this->dir())) {
            mkdir($this->dir(), 0700, true);
        }
        $fh = fopen($file, 'c+');
        if (! $fh) {
            throw new RuntimeException("cannot open serial file: {$file}");
        }
        try {
            flock($fh, LOCK_EX);
            $cur = (int) trim((string) stream_get_contents($fh));
            $next = max(1000, $cur + 1);
            ftruncate($fh, 0);
            rewind($fh);
            fwrite($fh, (string) $next."\n");
            fflush($fh);

            return $next;
        } finally {
            flock($fh, LOCK_UN);
            fclose($fh);
        }
    }

    private function writeOpensslConfig(array $sans = []): string
    {
        $sanLine = $sans ? 'subjectAltName='.implode(',', $sans)."\n" : '';
        $body = <<<CONF
[req]
distinguished_name = dn
[dn]
[v3_ca]
basicConstraints = critical,CA:TRUE
keyUsage = critical,keyCertSign,cRLSign
subjectKeyIdentifier = hash
authorityKeyIdentifier = keyid:always,issuer
[v3_server]
basicConstraints = CA:FALSE
keyUsage = critical,digitalSignature,keyEncipherment
extendedKeyUsage = serverAuth
subjectKeyIdentifier = hash
authorityKeyIdentifier = keyid,issuer
{$sanLine}[v3_client]
basicConstraints = CA:FALSE
keyUsage = critical,digitalSignature
extendedKeyUsage = clientAuth
subjectKeyIdentifier = hash
authorityKeyIdentifier = keyid,issuer
CONF;
        $tmp = tempnam(sys_get_temp_dir(), 'lanmon_ossl_');
        file_put_contents($tmp, $body);

        return $tmp;
    }

    private function firstCnFromSans(array $sans): string
    {
        foreach ($sans as $s) {
            if (str_contains($s, ':')) {
                return explode(':', $s, 2)[1];
            }
        }

        return 'localhost';
    }

    private function writeAtomic(string $path, string $contents, int $mode): void
    {
        $tmp = $path.'.tmp.'.bin2hex(random_bytes(4));
        $prev = umask(0077);
        try {
            touch($tmp);
            @chmod($tmp, $mode);
            file_put_contents($tmp, $contents);
        } finally {
            umask($prev);
        }
        rename($tmp, $path);
    }

    private function osslError(): string
    {
        $errs = [];
        while (($e = openssl_error_string()) !== false) {
            $errs[] = $e;
        }

        return implode('; ', $errs);
    }
}
