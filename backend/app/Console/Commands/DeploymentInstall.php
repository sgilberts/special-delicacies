<?php

namespace App\Console\Commands;

use App\Services\DeploymentService;
use Illuminate\Console\Command;

/**
 * Initial deployment from the server console.
 *
 * This is the only path that may migrate and seed before an administrator
 * exists. It is never exposed over HTTP, so there is no unauthenticated
 * migration endpoint to protect.
 */
class DeploymentInstall extends Command
{
    protected $signature = 'deploy:install
        {--status : Show the deployment status and exit}
        {--with-accounts : Also create the starter Super Administrator and staff accounts}
        {--skip-seed : Run migrations only}
        {--force : Skip the interactive confirmation}';

    protected $description = 'Initialise the database (connectivity, migrations, approved seeders) without an administrator login.';

    public function handle(DeploymentService $deployment): int
    {
        if ($this->option('status')) {
            return $this->showStatus($deployment);
        }

        if ($this->input->isInteractive() && ! $this->option('force')) {
            $this->line('This will run pending migrations and the approved initial seeders on <comment>'.app()->environment().'</comment>.');
            $this->line('Existing data and applied migrations are preserved; nothing is reset or wiped.');
            if (! $this->confirm('Continue?', true)) {
                $this->warn('Deployment cancelled.');

                return self::FAILURE;
            }
        }

        $result = $deployment->install(
            withAccounts: (bool) $this->option('with-accounts'),
            skipSeed: (bool) $this->option('skip-seed'),
            progress: fn (string $line) => $this->line('  '.$line),
        );

        $this->newLine();
        $this->table(
            ['Step', 'Result', 'Detail'],
            array_map(fn (array $step) => [$step['step'], $step['ok'] ? 'OK' : 'FAILED', $step['detail'] ?? ''], $result['steps']),
        );

        if ($result['success']) {
            $this->info($result['message']);
            $this->line('Deployment Management is now available in the administrator Settings page.');

            return self::SUCCESS;
        }

        $this->error($result['message']);
        if (($result['output'] ?? '') !== '') {
            $this->line($result['output']);
        }
        $this->line('Fix the reported problem and run the command again; it is safe to retry.');

        return self::FAILURE;
    }

    private function showStatus(DeploymentService $deployment): int
    {
        $status = $deployment->status();

        $this->table(['Item', 'Value'], [
            ['Environment', $status['environment']],
            ['Database', $status['database']['driver'].' / '.$status['database']['database']],
            ['Database reachable', $status['database']['connected'] ? 'yes' : 'no'],
            ['Deployment initialised', $status['initialized'] ? 'yes ('.$status['initialized_at'].')' : 'no'],
            ['Deployment management', $status['management_enabled'] ? 'enabled' : 'disabled'],
            ['Bootstrap available', $status['bootstrap_available'] ? 'yes' : 'no (already installed)'],
            ['Migrations applied', (string) $status['migrations']['applied_count']],
            ['Migrations pending', (string) $status['migrations']['pending_count']],
        ]);

        if ($status['migrations']['pending_count'] > 0) {
            $this->newLine();
            $this->line('Pending migrations:');
            foreach ($status['migrations']['pending'] as $migration) {
                $this->line('  - '.$migration);
            }
        }

        $this->newLine();
        $this->line('Approved seeders:');
        foreach ($status['seeders'] as $seeder) {
            $this->line(sprintf('  - %-28s %-10s %s', $seeder['label'], $seeder['group'], $seeder['last_status'] ?? 'never run'));
        }

        return self::SUCCESS;
    }
}
