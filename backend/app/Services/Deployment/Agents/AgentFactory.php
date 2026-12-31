<?php

namespace App\Services\Deployment\Agents;

use App\Models\DeploymentEnvironment;

/** Pick the transport an environment is configured to use. */
final class AgentFactory
{
    public function for(DeploymentEnvironment $environment): DeploymentAgent
    {
        return match ($environment->agent_mode) {
            DeploymentEnvironment::AGENT_SSH => new SshAgent(),
            DeploymentEnvironment::AGENT_HTTP => new HttpAgent(),
            default => new LocalAgent(),
        };
    }
}
