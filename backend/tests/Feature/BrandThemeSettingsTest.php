<?php

namespace Tests\Feature;

use App\Models\Permission;
use App\Models\RestaurantSetting;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Administrator-configured global brand colours and the branded loader.
 *
 * The public website reads the same settings, so one save updates the whole
 * application without a second theme system.
 */
class BrandThemeSettingsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
    }

    public function test_brand_colours_are_normalised_and_published_to_the_public_website(): void
    {
        Sanctum::actingAs($this->staff('settings-manager', ['settings.view', 'settings.manage']));

        $this->putJson('/api/v1/admin/settings', [
            'settings' => [
                ['key' => 'brand_primary_color', 'value' => '#2A1E17', 'group' => 'theme'],
                ['key' => 'brand_accent_color', 'value' => 'B86', 'group' => 'theme'],
                ['key' => 'page_loader_enabled', 'value' => 'false', 'group' => 'theme'],
                ['key' => 'restaurant_city', 'value' => 'Accra', 'group' => 'general'],
                ['key' => 'restaurant_country', 'value' => 'Ghana', 'group' => 'general'],
            ],
        ])->assertOk();

        $this->assertSame('#2a1e17', RestaurantSetting::getValue('brand_primary_color'));
        $this->assertSame('#bb8866', RestaurantSetting::getValue('brand_accent_color'));
        $this->assertSame('false', RestaurantSetting::getValue('page_loader_enabled'));

        // The public website receives the same values on its own endpoint.
        $public = $this->getJson('/api/v1/content')->assertOk();
        $this->assertSame('#2a1e17', $public->json('data.brand_primary_color'));
        $this->assertSame('#bb8866', $public->json('data.brand_accent_color'));
        $this->assertFalse($public->json('data.page_loader_enabled'));
        $this->assertSame('Accra', $public->json('data.restaurant_city'));
        $this->assertSame('Ghana', $public->json('data.restaurant_country'));
    }

    public function test_an_invalid_colour_is_cleared_rather_than_stored(): void
    {
        Sanctum::actingAs($this->staff('settings-manager', ['settings.manage']));

        $this->putJson('/api/v1/admin/settings', [
            'settings' => [
                ['key' => 'brand_accent_color', 'value' => 'not-a-colour', 'group' => 'theme'],
            ],
        ])->assertOk();

        $this->assertNull(RestaurantSetting::getValue('brand_accent_color'));
    }

    public function test_only_settings_managers_can_change_the_brand_colours(): void
    {
        Sanctum::actingAs($this->staff('chef', ['orders.view']));

        $this->putJson('/api/v1/admin/settings', [
            'settings' => [
                ['key' => 'brand_accent_color', 'value' => '#123456', 'group' => 'theme'],
            ],
        ])->assertForbidden();
    }

    private function staff(string $slug, array $permissions): User
    {
        $user = User::factory()->create(['is_active' => true]);
        $role = Role::create(['name' => ucfirst($slug), 'slug' => $slug]);

        foreach ($permissions as $permission) {
            $role->permissions()->attach(Permission::where('slug', $permission)->firstOrFail());
        }

        $user->roles()->attach($role);

        return $user;
    }
}
