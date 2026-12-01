<?php

namespace App\Console\Commands;

use App\Models\EnrollmentToken;
use Illuminate\Console\Command;

class CreateEnrollmentToken extends Command
{
    protected $signature = 'lanmon:enrollment-token {--label=} {--hours=24 : validity, 0 = no expiry} {--uses= : max enrollments}';

    protected $description = 'Issue an enrollment token for installing agents';

    public function handle(): int
    {
        $hours = (int) $this->option('hours');
        [$t, $plain] = EnrollmentToken::issue($this->option('label'), $hours ?: null,
            $this->option('uses') !== null ? (int) $this->option('uses') : null);
        $this->line($plain);
        $this->comment(sprintf('expires: %s, max uses: %s (shown once, only the hash is stored)',
            $t->expires_at?->toDateTimeString() ?? 'never', $t->max_uses ?? 'unlimited'), 'v');

        return self::SUCCESS;
    }
}
