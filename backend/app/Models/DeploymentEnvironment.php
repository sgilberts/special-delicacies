<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One deployable environment: where the code lives and how the server reaches
 * it. Directories are stored per environment because a ServBay install on
 * Windows, a shared-hosting account and a VPS never share a layout.
 */
#[Fillable([
    'name',
    'type',
    'agent_mode',
    'endpoint',
    'agent_port',
    'ssh_user',
    'ssh_private_key',
    'agent_token',
    'project_dir',
    'frontend_dir',
    'backend_dir',
    'branch',
    'repository_url',
    'is_active',
    'connection_status',
    'connection_detail',
    'last_checked_at',
    'last_sync_at',
    'last_build_at',
    'last_build_status',
    'last_build_scope',
    'deployed_commit',
    'deployed_commit_at',
    'created_by',
])]
class DeploymentEnvironment extends Model
{
    public const TYPE_LOCAL_SERVBAY = 'local_servbay';
    public const TYPE_LOCAL_OTHER = 'local_other';
    public const TYPE_SHARED_HOSTING = 'shared_hosting';
    public const TYPE_VPS = 'vps';
    public const TYPE_STAGING = 'staging';
    public const TYPE_PRODUCTION = 'production';

    public const TYPES = [
        self::TYPE_LOCAL_SERVBAY,
        self::TYPE_LOCAL_OTHER,
        self::TYPE_SHARED_HOSTING,
        self::TYPE_VPS,
        self::TYPE_STAGING,
        self::TYPE_PRODUCTION,
    ];

    public const AGENT_LOCAL = 'local';
    public const AGENT_SSH = 'ssh';
    public const AGENT_HTTP = 'http';

    public const AGENTS = [self::AGENT_LOCAL, self::AGENT_SSH, self::AGENT_HTTP];

    public const STATUS_UNKNOWN = 'unknown';
    public const STATUS_CONNECTED = 'connected';
    public const STATUS_DISCONNECTED = 'disconnected';

    protected function casts(): array
    {
        return [
            'ssh_private_key' => 'encrypted',
            'agent_token' => 'encrypted',
            'is_active' => 'boolean',
            'agent_port' => 'integer',
            'last_checked_at' => 'datetime',
            'last_sync_at' => 'datetime',
            'last_build_at' => 'datetime',
            'deployed_commit_at' => 'datetime',
        ];
    }

    public function operations(): HasMany
    {
        return $this->hasMany(DeploymentOperation::class, 'environment_id');
    }

    public function isLocal(): bool
    {
        return $this->agent_mode === self::AGENT_LOCAL;
    }

    /** Frontend directory relative to the project, when configured. */
    public function frontendRelative(): ?string
    {
        return $this->relative($this->frontend_dir);
    }

    /** Backend directory relative to the project, when configured. */
    public function backendRelative(): ?string
    {
        return $this->relative($this->backend_dir);
    }

    /**
     * Normalise a configured directory to a path relative to the project
     * directory. Accepts an absolute path inside the project or a relative one.
     */
    public function relative(?string $path): ?string
    {
        $path = trim(str_replace('\\', '/', (string) $path));
        if ($path === '') {
            return null;
        }

        $project = rtrim(str_replace('\\', '/', (string) $this->project_dir), '/');
        if ($project !== '' && str_starts_with($path, $project)) {
            $path = ltrim(substr($path, strlen($project)), '/');
        }

        return trim($path, '/') === '' ? null : trim($path, '/');
    }

    /** A short, safe label for the operation history. */
    public function reference(): string
    {
        return $this->name.' ('.$this->type.')';
    }
}
