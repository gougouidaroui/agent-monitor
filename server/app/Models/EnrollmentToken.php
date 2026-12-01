<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class EnrollmentToken extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['expires_at' => 'datetime', 'revoked_at' => 'datetime'];
    }

    /** Creates a token and returns [model, plaintext]. Only the hash is stored. */
    public static function issue(?string $label = null, ?int $hours = 24, ?int $maxUses = null): array
    {
        $plain = 'enr_'.Str::random(40);
        $model = static::create([
            'token_hash' => hash('sha256', $plain),
            'label' => $label,
            'expires_at' => $hours ? now()->addHours($hours) : null,
            'max_uses' => $maxUses,
        ]);

        return [$model, $plain];
    }

    /** @param bool $lock row-lock the token (call inside a transaction) so max_uses holds under concurrency */
    public static function findUsable(string $plain, bool $lock = false): ?self
    {
        $q = static::where('token_hash', hash('sha256', $plain));
        $t = ($lock ? $q->lockForUpdate() : $q)->first();
        if (! $t || $t->revoked_at || ($t->expires_at && $t->expires_at->isPast())
            || ($t->max_uses !== null && $t->uses >= $t->max_uses)) {
            return null;
        }

        return $t;
    }
}
