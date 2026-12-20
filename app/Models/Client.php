<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Client extends Model
{
    protected $fillable = [
        'name',
        'ip',
        'description',
        'type',
        'port',
        'guid',
        'hostname'
    ];

    public function agent(): HasOne
    {
        return $this->hasOne(Agent::class);
    }

    public function sshKeys()
    {
        return $this->belongsTo(SshKeys::class);
    }
}
