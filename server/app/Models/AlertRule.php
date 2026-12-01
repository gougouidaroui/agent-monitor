<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AlertRule extends Model
{
    public const OPERATORS = ['>', '>=', '<', '<='];

    public const SEVERITIES = ['info', 'warning', 'critical'];

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'threshold' => 'float',
            'recover_threshold' => 'float',
            'notify_on_resolve' => 'boolean',
            'enabled' => 'boolean',
        ];
    }

    public function agent(): BelongsTo
    {
        return $this->belongsTo(Agent::class);
    }

    public function states(): HasMany
    {
        return $this->hasMany(AlertState::class);
    }

    public function alerts(): HasMany
    {
        return $this->hasMany(Alert::class);
    }

    public function isWildcard(): bool
    {
        return str_ends_with($this->metric, '.*');
    }

    /** Returns every matching [target, value] pair from an agent's metric map. */
    public function extractTargets(array $metrics): array
    {
        if (! $this->isWildcard()) {
            if (! array_key_exists($this->metric, $metrics) || ! is_numeric($metrics[$this->metric])) {
                return [];
            }

            return [['target' => '', 'metric' => $this->metric, 'value' => (float) $metrics[$this->metric]]];
        }

        $prefix = substr($this->metric, 0, -1); // e.g. 'disk.*' -> 'disk.'
        $out = [];
        foreach ($metrics as $key => $val) {
            if (str_starts_with((string) $key, $prefix) && is_numeric($val)) {
                $out[] = ['target' => (string) $key, 'metric' => (string) $key, 'value' => (float) $val];
            }
        }

        return $out;
    }

    public function breaches(float $value): bool
    {
        if ($this->threshold === null) {
            return false;
        }

        return match ($this->operator) {
            '>' => $value > $this->threshold,
            '>=' => $value >= $this->threshold,
            '<' => $value < $this->threshold,
            '<=' => $value <= $this->threshold,
            default => false,
        };
    }

    public function recovers(float $value): bool
    {
        if ($this->recover_threshold === null) {
            return ! $this->breaches($value);
        }

        return match ($this->operator) {
            '>', '>=' => $value <= $this->recover_threshold,
            '<', '<=' => $value >= $this->recover_threshold,
            default => ! $this->breaches($value),
        };
    }
}
