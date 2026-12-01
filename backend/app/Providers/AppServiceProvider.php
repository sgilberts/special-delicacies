<?php

namespace App\Providers;

use App\Contracts\SmsOtpDelivery;
use App\Services\Intelligence\Assistant\Contracts\AssistantNarrator;
use App\Services\Intelligence\Assistant\DeterministicNarrator;
use App\Services\Sms\ArkeselSmsOtpDelivery;
use App\Services\UnavailableSmsOtpDelivery;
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
        // DEC-08: Arkesel is the only configured SMS OTP provider. Without the
        // provider selection and its credentials the app refuses to send rather
        // than falling back to a fake successful delivery.
        $this->app->bind(SmsOtpDelivery::class, function (): SmsOtpDelivery {
            $provider = strtolower(trim((string) config('services.sms.provider', '')));
            $apiKey = trim((string) config('services.sms.arkesel.api_key', ''));
            $senderId = trim((string) config('services.sms.arkesel.sender_id', ''));

            if ($provider === 'arkesel' && $apiKey !== '' && $senderId !== '') {
                return new ArkeselSmsOtpDelivery(
                    $apiKey,
                    $senderId,
                    (string) config('services.sms.endpoint'),
                    (bool) config('services.sms.arkesel.sandbox', false),
                    (int) config('services.sms.timeout', 10),
                    (int) config('services.sms.connect_timeout', 5),
                );
            }

            return new UnavailableSmsOtpDelivery();
        });

        // Phase 27: the default assistant narrator is deterministic and local.
        // An approved external provider would bind its own implementation here.
        $this->app->bind(AssistantNarrator::class, DeterministicNarrator::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureRateLimiting();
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
    }
}
