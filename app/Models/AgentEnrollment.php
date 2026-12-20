<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Lets an installer enroll computers for a while. Only the hash of its token is stored. */
class AgentEnrollment extends Model
{
    protected function casts(): array
    {
        return ['expires_at' => 'datetime'];
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }
}
