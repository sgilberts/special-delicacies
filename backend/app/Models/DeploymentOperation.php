<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * One deployment action (install, migrate, seed) and how it ended.
 *
 * Pre-authentication bootstrap work is recorded with actor_type "system" so it
 * never invents an administrator identity.
 */
#[Fillable([
    'action',
    'status',
    'actor_type',
    'actor_id',
    'actor_label',
    'environment',
    'summary',
    'output',
    'started_at',
    'finished_at',
])]
class DeploymentOperation extends Model
{
    public const STATUS_RUNNING = 'running';
    public const STATUS_SUCCESS = 'success';
    public const STATUS_FAILED = 'failed';

    public const ACTOR_SYSTEM = 'system';
    public const ACTOR_USER = 'user';

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    public function isSuccessful(): bool
    {
        return $this->status === self::STATUS_SUCCESS;
    }
}
