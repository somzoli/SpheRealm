<?php

namespace App\Models;

use App\Services\AgentPackages;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** The agent program of a computer or phone. */
class Agent extends Model
{
    use HasUuids;

    protected $hidden = ['secret'];

    protected function casts(): array
    {
        return [
            'secret' => 'encrypted',
            'update_requested' => 'boolean',
            'seen_at' => 'datetime',
        ];
    }

    /** An app on a phone or tablet. It tells about the device, but cannot control it or update itself. */
    public function isMobile(): bool
    {
        return $this->target === AgentPackages::ANDROID;
    }

    /** Linux or macOS: a terminal can be opened on it, not only its screen. */
    public function isUnix(): bool
    {
        return str_starts_with($this->target, 'linux') || str_starts_with($this->target, 'macos');
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function data(): HasMany
    {
        return $this->hasMany(AgentData::class);
    }
}
