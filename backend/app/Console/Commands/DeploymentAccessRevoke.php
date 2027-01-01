<?php

namespace App\Console\Commands;

use App\Services\Deployment\DeploymentAccessService;
use Illuminate\Console\Command;

final class DeploymentAccessRevoke extends Command
{
    protected $signature = 'deployment:access-revoke {id : Credential id shown when pairing was created}';

    protected $description = 'Revoke a Deployment Settings pairing credential and its active session';

    public function handle(DeploymentAccessService $access): int
    {
        $id = filter_var($this->argument('id'), FILTER_VALIDATE_INT);
        if ($id === false || ! $access->revoke((int) $id)) {
            $this->error('That deployment credential was not found or was already revoked.');

            return self::FAILURE;
        }

        $this->info('Deployment credential revoked. Any active session is now invalid.');

        return self::SUCCESS;
    }
}
