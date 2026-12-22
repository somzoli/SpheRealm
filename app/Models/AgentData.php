<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** What an agent told last: the answer to an operation, for the time when it is not connected. */
class AgentData extends Model
{
    protected $table = 'agent_data';

    public $timestamps = false;

    protected function casts(): array
    {
        return ['data' => 'array', 'known_at' => 'datetime'];
    }
}
