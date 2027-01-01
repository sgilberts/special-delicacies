<?php

namespace Tests\Feature;

use App\Models\RestaurantSetting;
use App\Services\Deployment\DeploymentAccessService;
use App\Services\DeploymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DeploymentAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_pairing_allows_normal_retries_before_the_rate_limit(): void
    {
        $destination = rtrim((string) config('app.frontend_url'), '/').'/deployment-settings?deployment-access=invalid';

        for ($attempt = 0; $attempt < 6; $attempt++) {
            $this->post('/api/v1/deployment/access/pair', ['pairing_code' => 'invalid-code'])
                ->assertRedirect($destination);
        }
    }

    public function test_a_one_time_pairing_code_creates_an_http_only_deployment_session_without_an_app_login(): void
    {
        RestaurantSetting::setValue(DeploymentService::SETTING_ENABLED, 'true', 'deployment');
        [$credential, $pairingCode] = app(DeploymentAccessService::class)->issue('Independent deployer');

        $paired = $this->post('/api/v1/deployment/access/pair', ['pairing_code' => $pairingCode])
            ->assertRedirect(rtrim((string) config('app.frontend_url'), '/').'/deployment-settings');
        $cookie = $paired->getCookie(DeploymentAccessService::COOKIE, false);

        $this->assertNotNull($cookie);
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertSame('strict', $cookie->getSameSite());
        $this->assertNotSame($pairingCode, rawurldecode($cookie->getValue()));
        $this->assertNull($credential->fresh()->pairing_hash);
        $this->assertSame($credential->fresh()->session_hash, hash('sha256', rawurldecode($cookie->getValue())));

        $this->withUnencryptedCookie(DeploymentAccessService::COOKIE, rawurldecode($cookie->getValue()))
            ->withCredentials()
            ->getJson('/api/v1/deployment/access/status')
            ->assertOk()
            ->assertJsonPath('data.authorized', true);

        $this->withUnencryptedCookie(DeploymentAccessService::COOKIE, rawurldecode($cookie->getValue()))
            ->withHeader('Origin', (string) config('app.frontend_url'))
            ->withCredentials()
            ->postJson('/api/v1/admin/deployment-runs/push', [])
            ->assertStatus(422);
    }

    public function test_invalid_expired_and_revoked_access_cannot_reach_deployment_routes(): void
    {
        RestaurantSetting::setValue(DeploymentService::SETTING_ENABLED, 'true', 'deployment');
        $access = app(DeploymentAccessService::class);
        [$expired, $expiredCode] = $access->issue('Expired deployer');
        $expired->forceFill(['pairing_expires_at' => now()->subMinute()])->save();

        $this->post('/api/v1/deployment/access/pair', ['pairing_code' => $expiredCode])
            ->assertRedirect(rtrim((string) config('app.frontend_url'), '/').'/deployment-settings?deployment-access=invalid');
        $this->withCredentials()
            ->getJson('/api/v1/admin/deployment/status')->assertUnauthorized();

        [$shortSession, $shortCode] = $access->issue('Expired session test');
        $shortPair = $this->post('/api/v1/deployment/access/pair', ['pairing_code' => $shortCode]);
        $shortCookie = $shortPair->getCookie(DeploymentAccessService::COOKIE, false);
        $shortSession->forceFill(['session_expires_at' => now()->subMinute()])->save();
        $this->withUnencryptedCookie(DeploymentAccessService::COOKIE, rawurldecode((string) $shortCookie?->getValue()))
            ->withCredentials()
            ->getJson('/api/v1/admin/deployment/status')
            ->assertUnauthorized();

        [$credential, $pairingCode] = $access->issue('Revoked deployer');
        $paired = $this->post('/api/v1/deployment/access/pair', ['pairing_code' => $pairingCode]);
        $cookie = $paired->getCookie(DeploymentAccessService::COOKIE, false);
        $this->assertNotNull($cookie);
        $this->assertTrue($access->revoke($credential->id));

        $this->withUnencryptedCookie(DeploymentAccessService::COOKIE, rawurldecode($cookie->getValue()))
            ->withCredentials()
            ->getJson('/api/v1/admin/deployment/status')
            ->assertUnauthorized();
    }

    public function test_deployment_pair_codes_are_never_returned_by_public_status_or_overview(): void
    {
        RestaurantSetting::setValue(DeploymentService::SETTING_ENABLED, 'true', 'deployment');
        [, $pairingCode] = app(DeploymentAccessService::class)->issue('Redaction check');

        $status = $this->withCredentials()
            ->getJson('/api/v1/deployment/access/status')->assertOk();
        $overview = $this->getJson('/api/v1/deployment/overview')->assertOk();

        $this->assertStringNotContainsString($pairingCode, (string) $status->getContent());
        $this->assertStringNotContainsString($pairingCode, (string) $overview->getContent());
    }
}
