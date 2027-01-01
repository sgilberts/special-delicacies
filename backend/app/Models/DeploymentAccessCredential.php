<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable([
    'label',
    'pairing_hash',
    'pairing_expires_at',
    'session_hash',
    'session_expires_at',
    'last_used_at',
    'revoked_at',
])]
class DeploymentAccessCredential extends Model
{
    protected function casts(): array
    {
        return [
            'pairing_expires_at' => 'datetime',
            'session_expires_at' => 'datetime',
            'last_used_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }
}
