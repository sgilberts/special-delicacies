<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\DeploymentService;
use Illuminate\Http\JsonResponse;

/**
 * The public face of deployment management.
 *
 * Deployment Settings lives on the public website, so two endpoints answer
 * without a session: the availability flag the footer needs to decide whether
 * the link exists, and the read-only overview the page renders before anyone
 * signs in. Neither returns a credential, a URL list, an actor identity or an
 * environment file: everything sensitive stays on the Super Administrator
 * endpoints under /admin/deployment.
 *
 * While an administrator has the feature switched off the overview answers 404
 * exactly like the protected routes, so a bookmarked URL learns nothing.
 */
class PublicDeploymentController extends Controller
{
    public function __construct(private readonly DeploymentService $deployment) {}

    /**
     * Whether deployment management is available.
     *
     * This one answers even while the feature is off: it is the switch the
     * footer and the page use to learn that the page must disappear.
     */
    public function availability(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => ['enabled' => $this->deployment->managementEnabled()],
        ]);
    }

    /** Read-only deployment overview for the public page. */
    public function overview(): JsonResponse
    {
        abort_unless($this->deployment->managementEnabled(), 404, 'Not found.');

        $status = $this->deployment->status();

        return response()->json([
            'success' => true,
            'data' => [
                'initialized' => $status['initialized'],
                'initialized_at' => $status['initialized_at'],
                'last_install_at' => $status['last_install_at'],
                'management_enabled' => $status['management_enabled'],
                'environment' => $status['environment'],
                'database' => [
                    'connected' => $status['database']['connected'],
                    'driver' => $status['database']['driver'],
                ],
                'migrations' => [
                    'applied_count' => $status['migrations']['applied_count'],
                    'pending_count' => $status['migrations']['pending_count'],
                ],
                'seeders' => array_map(static fn (array $seeder): array => [
                    'key' => $seeder['key'],
                    'label' => $seeder['label'],
                    'group' => $seeder['group'],
                    'description' => $seeder['description'],
                    'last_status' => $seeder['last_status'],
                    'last_run_at' => $seeder['last_run_at'],
                ], $status['seeders']),
                // Actor identities stay on the administrator endpoint.
                'operations' => array_map(static fn (array $operation): array => [
                    'id' => $operation['id'],
                    'action' => $operation['action'],
                    'status' => $operation['status'],
                    'summary' => $operation['summary'],
                    'finished_at' => $operation['finished_at'],
                ], $status['operations']),
                'health' => $this->deployment->health(),
            ],
        ]);
    }
}
