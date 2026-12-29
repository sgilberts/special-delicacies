<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Contracts\ReportsProviderReference;
use App\Http\Controllers\Controller;
use App\Services\AuditService;
use App\Services\Communication\CommunicationDeliveryLogger;
use App\Services\Communication\CommunicationSettings;
use App\Services\GhanaPhoneNumber;
use App\Services\RestaurantBranding;
use App\Services\UnavailableSmsOtpDelivery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Administrator-controlled password-recovery delivery.
 *
 * Secrets are written through RestaurantSetting (encrypted at rest) and are
 * never returned to the browser — only whether each one is configured.
 */
class AdminCommunicationSettingsController extends Controller
{
    /** Non-secret settings that may be saved directly. */
    private const PLAIN_KEYS = [
        'recovery_mode', 'sms_provider', 'recovery_otp_expiry_minutes',
        'email_enabled', 'smtp_host', 'smtp_port', 'smtp_encryption', 'smtp_username',
        'mail_from_address', 'mail_from_name',
        'arkesel_enabled', 'arkesel_sender_id', 'arkesel_sandbox',
        'hubtel_enabled', 'hubtel_sender_id',
    ];

    /** Secret settings that are only replaced when a new value is supplied. */
    private const SECRET_KEYS = ['smtp_password', 'arkesel_api_key', 'hubtel_client_id', 'hubtel_client_secret'];

    public function __construct(
        private readonly CommunicationSettings $settings,
        private readonly CommunicationDeliveryLogger $deliveries,
        private readonly AuditService $audit,
    ) {}

    public function index(): JsonResponse
    {
        return response()->json(['success' => true, 'data' => [
            'settings' => $this->settings->summary(),
            'recovery_modes' => CommunicationSettings::MODES,
            'sms_providers' => CommunicationSettings::SMS_PROVIDERS,
            'deliveries' => $this->deliveries->recent(25)->map(fn ($delivery) => [
                'id' => $delivery->id,
                'channel' => $delivery->channel,
                'provider' => $delivery->provider,
                'purpose' => $delivery->purpose,
                'recipient_reference' => substr($delivery->recipient_hash, 0, 12),
                'status' => $delivery->status,
                'failure_category' => $delivery->failure_category,
                'provider_reference' => $delivery->provider_reference,
                'created_at' => $delivery->created_at?->toIso8601String(),
            ])->values(),
        ]]);
    }

    public function update(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'recovery_mode' => ['required', 'string', 'in:'.implode(',', CommunicationSettings::MODES)],
            'sms_provider' => ['required', 'string', 'in:'.implode(',', CommunicationSettings::SMS_PROVIDERS)],
            'recovery_otp_expiry_minutes' => ['required', 'integer', 'min:1', 'max:60'],
            'email_enabled' => ['sometimes', 'boolean'],
            'smtp_host' => ['nullable', 'string', 'max:255'],
            'smtp_port' => ['nullable', 'integer', 'min:1', 'max:65535'],
            'smtp_encryption' => ['nullable', 'string', 'in:tls,ssl,none'],
            'smtp_username' => ['nullable', 'string', 'max:255'],
            'smtp_password' => ['nullable', 'string', 'max:2000'],
            'mail_from_address' => ['nullable', 'email', 'max:255'],
            'mail_from_name' => ['nullable', 'string', 'max:120'],
            'arkesel_enabled' => ['sometimes', 'boolean'],
            'arkesel_api_key' => ['nullable', 'string', 'max:500'],
            'arkesel_sender_id' => ['nullable', 'string', 'max:32'],
            'arkesel_sandbox' => ['sometimes', 'boolean'],
            'hubtel_enabled' => ['sometimes', 'boolean'],
            'hubtel_client_id' => ['nullable', 'string', 'max:500'],
            'hubtel_client_secret' => ['nullable', 'string', 'max:500'],
            'hubtel_sender_id' => ['nullable', 'string', 'max:32'],
        ]);

        // A sender name equal to the restaurant's own name is not an override:
        // storing it would freeze the From name at today's value after a rename.
        if (trim((string) ($validated['mail_from_name'] ?? '')) === app(RestaurantBranding::class)->name()) {
            $validated['mail_from_name'] = '';
        }

        $before = $this->settings->summary();

        DB::transaction(function () use ($validated, $request, $before): void {
            foreach (self::PLAIN_KEYS as $key) {
                if (array_key_exists($key, $validated)) {
                    $value = is_bool($validated[$key])
                        ? ($validated[$key] ? 'true' : 'false')
                        : (string) $validated[$key];
                    $this->settings->put($key, $value);
                }
            }
            foreach (self::SECRET_KEYS as $key) {
                if (filled($validated[$key] ?? null)) {
                    $this->settings->put($key, (string) $validated[$key]);
                }
            }

            $this->audit->log(
                $request->user(),
                'communication_settings.update',
                'Updated password-recovery email and SMS delivery settings.',
                null,
                $before,
                $this->settings->summary(),
                $request,
            );
        });

        $this->settings->applyMailConfiguration();

        return response()->json([
            'success' => true,
            'message' => 'Communication settings saved. Secrets are stored encrypted and are never returned.',
            'data' => ['settings' => $this->settings->summary()],
        ]);
    }

    /** Explicit administrator action — sends one test email. */
    public function testEmail(Request $request): JsonResponse
    {
        $values = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'email_enabled' => ['sometimes', 'boolean'],
            'smtp_host' => ['nullable', 'string', 'max:255'],
            'smtp_port' => ['nullable', 'integer', 'min:1', 'max:65535'],
            'smtp_encryption' => ['nullable', 'string', 'in:tls,ssl,none'],
            'smtp_username' => ['nullable', 'string', 'max:255'],
            'smtp_password' => ['nullable', 'string', 'max:2000'],
            'mail_from_address' => ['nullable', 'email', 'max:255'],
            'mail_from_name' => ['nullable', 'string', 'max:120'],
        ]);

        $draftProvided = array_key_exists('smtp_host', $values)
            || array_key_exists('smtp_port', $values)
            || array_key_exists('smtp_encryption', $values)
            || array_key_exists('smtp_username', $values)
            || array_key_exists('smtp_password', $values)
            || array_key_exists('mail_from_address', $values)
            || array_key_exists('mail_from_name', $values);

        if ($draftProvided) {
            if (! $this->settings->applyMailConfigurationFrom($values)) {
                $this->deliveries->record('email', 'smtp', 'test', $values['email'], 'failed', 'not_configured');

                return response()->json([
                    'success' => false,
                    'message' => 'Email delivery is not configured. Enter a valid SMTP host first.',
                ], 422);
            }
        } else {
            $this->settings->applyMailConfiguration();
            $driver = (string) config('mail.default');
            if (in_array($driver, ['log', 'array'], true)) {
                $this->deliveries->record('email', 'smtp', 'test', $values['email'], 'failed', 'not_configured');

                return response()->json([
                    'success' => false,
                    'message' => 'Email delivery is not configured. Save a valid SMTP host and enable email delivery first.',
                ], 422);
            }
        }

        $brandName = app(RestaurantBranding::class)->name();

        try {
            Mail::raw(
                "This is a test message from {$brandName}.\n\n"
                ."If you received it, email delivery is working.\n"
                ."Sent at ".now()->toIso8601String().'.',
                fn ($message) => $message->to($values['email'])->subject($brandName.' — SMTP test'),
            );
            $this->deliveries->record('email', 'smtp', 'test', $values['email'], 'accepted');

            $enabled = array_key_exists('email_enabled', $values)
                ? (bool) $values['email_enabled']
                : $this->settings->emailEnabled();
            $note = $enabled
                ? ''
                : ' Note: Email (SMTP) is currently disabled — check Enabled and save settings to activate live emails.';

            return response()->json([
                'success' => true,
                'message' => 'The SMTP server accepted the test message. Acceptance is not a guarantee of inbox delivery.'.$note,
            ]);
        } catch (Throwable $exception) {
            $this->deliveries->record('email', 'smtp', 'test', $values['email'], 'failed', 'delivery_failed');

            $secret = (string) ($values['smtp_password'] ?? $this->settings->get('smtp_password', ''));
            $detail = trim($exception->getMessage());
            if ($secret !== '') {
                $detail = str_replace($secret, '***', $detail);
            }
            $suffix = $detail !== '' ? ' Details: '.mb_substr($detail, 0, 200) : '';

            return response()->json([
                'success' => false,
                'message' => 'The SMTP server rejected the test message ('.$exception::class.'). Check the host, port, encryption and credentials.'.$suffix,
            ], 422);
        }
    }

    /** Explicit administrator action — sends one test SMS through one provider. */
    public function testSms(Request $request): JsonResponse
    {
        $values = $request->validate([
            'provider' => ['required', 'string', 'in:'.implode(',', CommunicationSettings::SMS_PROVIDERS)],
            'phone' => ['required', 'string', 'max:30'],
            'arkesel_enabled' => ['sometimes', 'boolean'],
            'arkesel_api_key' => ['nullable', 'string', 'max:500'],
            'arkesel_sender_id' => ['nullable', 'string', 'max:32'],
            'arkesel_sandbox' => ['sometimes', 'boolean'],
            'hubtel_enabled' => ['sometimes', 'boolean'],
            'hubtel_client_id' => ['nullable', 'string', 'max:500'],
            'hubtel_client_secret' => ['nullable', 'string', 'max:500'],
            'hubtel_sender_id' => ['nullable', 'string', 'max:32'],
        ]);

        try {
            $phone = GhanaPhoneNumber::normalize($values['phone']);
        } catch (Throwable) {
            return response()->json(['success' => false, 'message' => 'Enter a valid Ghanaian phone number.'], 422);
        }

        $provider = $values['provider'];
        $draftProvided = array_key_exists('arkesel_sender_id', $values)
            || array_key_exists('arkesel_api_key', $values)
            || array_key_exists('arkesel_sandbox', $values)
            || array_key_exists('hubtel_sender_id', $values)
            || array_key_exists('hubtel_client_id', $values)
            || array_key_exists('hubtel_client_secret', $values);

        if ($draftProvided) {
            $adapter = $this->settings->smsAdapterFromValues($provider, $values);
            if ($adapter instanceof UnavailableSmsOtpDelivery) {
                $this->deliveries->record('sms', $provider, 'test', $phone, 'failed', 'not_configured');

                return response()->json([
                    'success' => false,
                    'message' => ucfirst($provider).' credentials and approved sender ID are required before testing.',
                ], 422);
            }
        } else {
            if (! $this->settings->providerConfigured($provider)) {
                $this->deliveries->record('sms', $provider, 'test', $phone, 'failed', 'not_configured');

                return response()->json([
                    'success' => false,
                    'message' => ucfirst($provider).' SMS is not configured. Enable it and save its credentials and sender ID first.',
                ], 422);
            }
            $adapter = $this->settings->smsAdapter($provider);
        }

        try {
            $adapter->send($phone, app(RestaurantBranding::class)->name().' test message. If you received this, SMS delivery is working.');
            $reference = $adapter instanceof ReportsProviderReference ? $adapter->providerReference() : null;
            $this->deliveries->record('sms', $provider, 'test', $phone, 'accepted', null, $reference);

            $enabledKey = $provider.'_enabled';
            $enabled = array_key_exists($enabledKey, $values)
                ? (bool) $values[$enabledKey]
                : $this->settings->bool($enabledKey);
            $note = $enabled
                ? ''
                : ' Note: '.ucfirst($provider).' is currently disabled — check Enabled and save settings to activate live SMS sending.';

            return response()->json([
                'success' => true,
                'message' => 'The provider accepted the test message. Acceptance is not a guarantee of handset delivery.'.$note,
                'data' => ['provider_reference' => $reference],
            ]);
        } catch (Throwable $exception) {
            $this->deliveries->record('sms', $provider, 'test', $phone, 'failed', 'delivery_failed');

            return response()->json([
                'success' => false,
                'message' => 'The SMS provider rejected the test message. Confirm the credentials and sender ID are valid and the number is reachable.',
            ], 422);
        }
    }
}
