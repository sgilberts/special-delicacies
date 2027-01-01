<?php

namespace App\Console\Commands;

use App\Services\Deployment\DeploymentAccessService;
use Illuminate\Console\Command;

final class DeploymentAccessPair extends Command
{
    protected $signature = 'deployment:access-pair {label=Deployment manager}';

    protected $description = 'Create a one-time pairing code for independent Deployment Settings access';

    public function handle(DeploymentAccessService $access): int
    {
        [$credential, $code] = $access->issue((string) $this->argument('label'));
        $this->newLine();
        $this->line('Credential id: '.$credential->id.' (use this id to revoke it later)');
        $this->info('One-time Deployment Settings pairing code (expires in 60 minutes):');
        $this->line($code);
        $this->warn('Copy this code now. It is stored only as a hash and cannot be shown again.');

        return self::SUCCESS;
    }
}
