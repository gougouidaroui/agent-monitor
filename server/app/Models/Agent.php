<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Cache;

class Agent extends Model
{
    protected $guarded = [];

    protected $hidden = ['token_hash'];

    protected function casts(): array
    {
        return [
            'config' => 'array',
            'last_metrics' => 'array',
            'last_metrics_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    public function commands(): HasMany
    {
        return $this->hasMany(AgentCommand::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(AgentEvent::class);
    }

    public function certificates(): HasMany
    {
        return $this->hasMany(AgentCertificate::class);
    }

    public function alerts(): HasMany
    {
        return $this->hasMany(Alert::class);
    }

    public function logEvent(string $type, array $details = []): void
    {
        $this->events()->create(['type' => $type, 'details' => $details ?: null]);
    }

    public static function watchCacheKey(int $id): string
    {
        return "agent:watched:{$id}";
    }

    /** Called by the UI while someone is looking at this machine, so it checks in faster. */
    public function watch(): void
    {
        Cache::put(self::watchCacheKey($this->id), true, config('lanmon.watch_ttl'));
    }

    public function isWatched(): bool
    {
        return Cache::has(self::watchCacheKey($this->id));
    }

    public static function findByToken(string $plain): ?self
    {
        return static::where('token_hash', hash('sha256', $plain))->whereNull('revoked_at')->first();
    }
}
