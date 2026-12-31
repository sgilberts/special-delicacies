<?php

namespace App\Services\Deployment\Agents;

use App\Models\DeploymentEnvironment;

/**
 * A way to execute approved operations on one environment.
 *
 * Three transports implement it: the local server process (the Laravel host
 * itself), restricted SSH commands, and the signed HTTP agent package that
 * runs on a ServBay Windows machine or a shared-hosting account.
 */
interface DeploymentAgent
{
    /** The transport name stored on the environment: local, ssh or http. */
    public function mode(): string;

    /**
     * Run one approved operation.
     *
     * @param  array<string, mixed>  $params
     * @param  callable(string): void|null  $onOutput  receives each output line as it arrives
     */
    public function run(DeploymentEnvironment $env, string $operation, array $params = [], ?callable $onOutput = null): AgentResult;
}
