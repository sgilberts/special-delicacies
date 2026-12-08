<?php

namespace App\Http\Middleware;

use App\Services\Communication\CommunicationSettings;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Applies the administrator's SMTP configuration before a request runs, so a
 * saved change takes effect immediately without restarting the application.
 * It never breaks a request when the settings table is not ready.
 */
class ApplyCommunicationSettings
{
    public function __construct(private readonly CommunicationSettings $settings) {}

    public function handle(Request $request, Closure $next): Response
    {
        try {
            $this->settings->applyMailConfiguration();
        } catch (Throwable) {
            // Fall back to the environment mail configuration.
        }

        return $next($request);
    }
}
