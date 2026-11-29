<?php

namespace Tests\Feature;

use App\Models\Reservation;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Routing audit — guards the difference between a missing route (404 from the
 * router), a missing record (404 from a controller), a permission refusal (403)
 * and an unauthenticated call (401). A frontend page that 404s because its API
 * path drifted is caught here before it reaches the browser.
 */
class RoutingAuditTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $waiter;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleAndPermissionSeeder::class);

        $this->admin = User::factory()->create();
        $this->admin->roles()->attach(Role::where('slug', 'admin')->first());

        $this->waiter = User::factory()->create();
        $this->waiter->roles()->attach(Role::where('slug', 'waiter-waitress')->first());
    }

    /**
     * The endpoints every administrative page and the public site depend on.
     * A page is only reachable when its endpoint is registered on this exact
     * prefix and method.
     *
     * @return array<int, array{0: string, 1: string}>
     */
    public static function expectedRoutes(): array
    {
        return [
            ['GET', 'api/v1/admin/reservations'],
            ['POST', 'api/v1/admin/reservations'],
            ['GET', 'api/v1/admin/reservations/{id}'],
            ['GET', 'api/v1/admin/reservations/availability'],
            ['GET', 'api/v1/admin/reservations/customers'],
            ['GET', 'api/v1/admin/reservations/venues'],
            ['GET', 'api/v1/admin/venues'],
            ['GET', 'api/v1/admin/venues/{id}'],
            ['GET', 'api/v1/admin/tables'],
            ['GET', 'api/v1/admin/tables/qr'],
            ['GET', 'api/v1/admin/customers'],
            ['GET', 'api/v1/admin/dashboard/stats'],
            ['GET', 'api/v1/admin/financials/snapshot'],
            ['GET', 'api/v1/admin/financials/reports'],
            ['GET', 'api/v1/admin/financials/refunds'],
            ['GET', 'api/v1/admin/financials/credit-notes'],
            ['GET', 'api/v1/admin/financials/credit-reversals'],
            ['GET', 'api/v1/admin/financials/payment-allocations/payments'],
            ['GET', 'api/v1/admin/customer-credit/balances'],
            ['GET', 'api/v1/admin/deposits'],
            ['GET', 'api/v1/admin/commercial-documents'],
            ['GET', 'api/v1/admin/chat/conversations'],
            ['GET', 'api/v1/admin/staff'],
            ['GET', 'api/v1/admin/roles'],
            ['GET', 'api/v1/admin/settings'],
            ['GET', 'api/v1/admin/content'],
            ['GET', 'api/v1/admin/audit-logs'],
            ['GET', 'api/v1/customer/quotations'],
            ['GET', 'api/v1/customer/invoices'],
            ['GET', 'api/v1/customer/deposits'],
            ['GET', 'api/v1/menu'],
            ['GET', 'api/v1/content'],
            ['GET', 'api/v1/orders'],
            ['GET', 'api/v1/orders/track/{orderNumber}'],
            ['GET', 'api/v1/delivery/orders'],
            ['GET', 'api/v1/table-lookup/{token}'],
            ['GET', 'api/v1/payments/verify/{reference}'],
        ];
    }

    #[DataProvider('expectedRoutes')]
    public function test_expected_route_is_registered_on_the_api_prefix(string $method, string $uri): void
    {
        $registered = collect(Route::getRoutes()->getRoutes())
            ->contains(fn ($route) => $route->uri() === $uri && in_array($method, $route->methods(), true));

        $this->assertTrue($registered, "{$method} /{$uri} is not registered.");
    }

    public function test_every_frontend_endpoint_uses_the_api_v1_prefix(): void
    {
        // Framework infrastructure routes are the only ones allowed outside the
        // API prefix. Anything else would mean the frontend and the API disagree
        // about where the application endpoints live.
        $allowed = ['/', 'up', 'broadcasting/auth', 'sanctum/csrf-cookie', 'storage/{path}'];

        $uris = collect(Route::getRoutes()->getRoutes())
            ->map(fn ($route) => $route->uri())
            ->filter(fn (string $uri) => ! str_starts_with($uri, 'api/') && ! in_array($uri, $allowed, true))
            ->values();

        $this->assertSame([], $uris->all(), 'Only API routes and framework infrastructure may exist outside /api.');
    }

    public function test_unauthenticated_api_request_without_json_accept_returns_401(): void
    {
        $response = $this->get('/api/v1/admin/reservations');

        $response->assertStatus(401);
        $response->assertHeader('Content-Type', 'application/json');
        $this->assertSame('Unauthenticated.', $response->json('message'));
    }

    public function test_unknown_api_route_returns_a_json_404(): void
    {
        $response = $this->get('/api/v1/admin/this-route-does-not-exist');

        $response->assertStatus(404);
        $response->assertHeader('Content-Type', 'application/json');
    }

    public function test_api_prefix_is_required_for_api_routes(): void
    {
        // The frontend base URL carries /api/v1; a request without it must not
        // silently resolve to a page.
        $this->get('/admin/reservations')->assertNotFound();
    }

    public function test_staff_without_permission_receives_403_not_404(): void
    {
        Sanctum::actingAs($this->waiter);

        $response = $this->getJson('/api/v1/admin/financials/snapshot');

        $response->assertStatus(403);
        $response->assertJsonPath('success', false);
    }

    public function test_missing_record_returns_404_while_the_route_still_exists(): void
    {
        Sanctum::actingAs($this->admin);

        $missingId = (Reservation::query()->max('id') ?? 0) + 999;

        $response = $this->getJson("/api/v1/admin/reservations/{$missingId}");

        $response->assertStatus(404);
        $response->assertJsonPath('message', 'Reservation not found.');
    }

    public function test_staff_account_cannot_read_the_customer_portal_api(): void
    {
        Sanctum::actingAs($this->admin);

        $response = $this->getJson('/api/v1/customer/profile');

        $response->assertStatus(403);
        $response->assertJsonPath('message', 'Customer account required.');
    }

    public function test_public_site_endpoints_answer_without_authentication(): void
    {
        $this->getJson('/api/v1/health')->assertOk();
        $this->getJson('/api/v1/content')->assertOk();
        $this->getJson('/api/v1/menu')->assertOk();
    }
}
