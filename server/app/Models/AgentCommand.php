<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AgentCommand extends Model
{
    public const FINAL = ['ok', 'error', 'timeout', 'expired', 'unknown'];

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'args' => 'array',
            'result' => 'array',
            'expires_at' => 'datetime',
            'delivered_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    public function agent(): BelongsTo
    {
        return $this->belongsTo(Agent::class);
    }

    public static function queue(Agent $agent, string $type, array $args = [], ?int $timeout = null,
        ?int $ttl = null, ?string $requestedBy = null): self
    {
        if (! in_array($type, config('lanmon.command_types'), true)) {
            throw new \InvalidArgumentException("unsupported command type: {$type}");
        }

        return static::create([
            'agent_id' => $agent->id,
            'type' => $type,
            'args' => $args ?: null,
            'timeout_s' => $timeout ?? config('lanmon.command_default_timeout'),
            'expires_at' => now()->addSeconds($ttl ?? config('lanmon.command_default_ttl')),
            'requested_by' => $requestedBy,
        ]);
    }

    public function toWire(): array
    {
        return [
            'id' => $this->id,
            'type' => $this->type,
            'args' => (object) ($this->args ?? []),
            'timeout' => $this->timeout_s,
            'expires_at' => $this->expires_at?->utc()->format('Y-m-d\TH:i:s\Z'),
        ];
    }
}
