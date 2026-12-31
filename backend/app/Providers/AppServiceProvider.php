<?php

namespace App\Providers;

use App\Contracts\SmsOtpDelivery;
use App\Services\Communication\CommunicationSettings;
use App\Services\Intelligence\Assistant\Contracts\AssistantNarrator;
use App\Services\Intelligence\Assistant\DeterministicNarrator;
use App\Services\MailBranding;
use App\Services\RestaurantBranding;
use App\Services\Sms\ConfiguredSmsOtpDelivery;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // DEC-08 / admin communication settings: the SMS adapter is resolved at
        // send time from the administrator's settings (Arkesel or Hubtel), with
        // the environment configuration as the fallback for existing
        // deployments. When nothing is configured the app refuses to send
        // rather than faking a successful delivery.
        $this->app->bind(SmsOtpDelivery::class, fn (): SmsOtpDelivery => new ConfiguredSmsOtpDelivery(
            $this->app->make(CommunicationSettings::class),
        ));

        // Phase 27: the default assistant narrator is deterministic and local.
        // An approved external provider would bind its own implementation here.
        $this->app->bind(AssistantNarrator::class, DeterministicNarrator::class);

        // One branding read per request, shared by every e-mail rendered in it.
        $this->app->scoped(RestaurantBranding::class, fn (): RestaurantBranding => new RestaurantBranding());
        $this->app->scoped(MailBranding::class, fn ($app): MailBranding => new MailBranding($app->make(RestaurantBranding::class)));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureRateLimiting();

        try {
            $this->app->make(CommunicationSettings::class)->applyMailConfiguration();
        } catch (\Throwable) {
            // Fall back to environment mail configuration when settings are not yet ready.
        }
    }

    /**
     * Configure rate limiters for the application.
     */
    protected function configureRateLimiting(): void
    {
        RateLimiter::for('login', function (Request $request) {
            return Limit::perMinute(5)
                ->by($request->input('email', '') . '|' . $request->ip())
                ->response(function () {
                    return response()->json([
                        'success' => false,
                        'message' => 'Too many login attempts. Please wait before trying again.',
                    ], 429);
                });
        });

        // Password recovery is limited per account identifier and IP so neither
        // a single account nor a single client can be used to spray requests.
        // Two-factor verification is limited per pending challenge and IP, so a
        // single account's brute-force attempts are throttled without locking
        // out unrelated users who share the same address.
        RateLimiter::for('two-factor', function (Request $request) {
            $challenge = (string) ($request->input('challenge_id') ?? '');

            return Limit::perMinute(8)
                ->by($challenge.'|'.$request->ip())
                ->response(function () {
                    return response()->json([
                        'success' => false,
                        'message' => 'Too many verification attempts. Please wait a minute before trying again.',
                    ], 429);
                });
        });

        // Passkey ceremonies are limited per pending challenge and IP. A
        // ceremony is single use, so this only bounds repeated attempts.
        RateLimiter::for('passkey', function (Request $request) {
            $challenge = (string) ($request->input('challenge_id') ?? '');

            return Limit::perMinute(10)
                ->by($challenge.'|'.$request->ip())
                ->response(function () {
                    return response()->json([
                        'success' => false,
                        'message' => 'Too many passkey attempts. Please wait a minute before trying again.',
                    ], 429);
                });
        });

        // Deployment control panel. A plain numeric `throttle:N,M` is keyed only
        // by the signed-in user, so every throttled admin request shares one
        // counter: loading the panel (or any other admin call) used to consume
        // the action budget and block every Artisan button with "Too Many
        // Attempts.". Each action now has its own per-user budget.
        RateLimiter::for('deployment-actions', function (Request $request) {
            $user = $request->user();

            return Limit::perMinute(10)
                ->by('deployment-action:'.($user?->getAuthIdentifier() ?? $request->ip()).'|'.$request->route('action'))
                ->response(function () {
                    return response()->json([
                        'success' => false,
                        'message' => 'That deployment action was run too many times. Wait a minute and try again.',
                    ], 429);
                });
        });

        RateLimiter::for('deployment-settings', function (Request $request) {
            $user = $request->user();

            return Limit::perMinute(30)
                ->by('deployment-settings:'.($user?->getAuthIdentifier() ?? $request->ip()))
                ->response(function () {
                    return response()->json([
                        'success' => false,
                        'message' => 'Too many deployment settings requests. Wait a minute and try again.',
                    ], 429);
                });
        });

        // GitHub synchronisation and build runs: expensive, so a handful per
        // minute per administrator. The deployment lock is what prevents two
        // runs at once; this only stops a runaway loop of requests.
        RateLimiter::for('deployment-runs', function (Request $request) {
            $user = $request->user();

            return Limit::perMinute(6)
                ->by('deployment-run:'.($user?->getAuthIdentifier() ?? $request->ip()))
                ->response(function () {
                    return response()->json([
                        'success' => false,
                        'message' => 'Too many synchronisation or build requests. Wait a minute and try again.',
                    ], 429);
                });
        });

        // Signed check-ins from the agent package on a remote host.
        RateLimiter::for('deployment-agent', function (Request $request) {
            return Limit::perMinute(60)
                ->by('deployment-agent:'.$request->ip())
                ->response(function () {
                    return response()->json(['ok' => false, 'error' => 'Too many agent requests.'], 429);
                });
        });

        RateLimiter::for('password-recovery', function (Request $request) {
            $identifier = strtolower((string) ($request->input('email') ?? $request->input('phone') ?? ''));

            return Limit::perMinute(5)
                ->by($identifier . '|' . $request->ip())
                ->response(function () {
                    return response()->json([
                        'success' => false,
                        'message' => 'Too many recovery attempts. Please wait a minute before trying again.',
                    ], 429);
                });
        });
    }
}
