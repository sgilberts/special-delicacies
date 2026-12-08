<?php

namespace Tests\Feature;

use App\Models\Customer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Customer password change and profile image, separate from the staff account
 * endpoints. The customer policy (minimum 10, confirmed) and the public-disk
 * avatar convention are reused rather than replaced.
 */
class CustomerProfileSecurityTest extends TestCase
{
    use RefreshDatabase;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->customer = Customer::create([
            'name' => 'Ama Mensah',
            'email' => 'ama.profile@example.test',
            'phone' => '0206000101',
            'password' => 'current-password-2026',
            'is_active' => true,
        ]);
    }

    public function test_customer_changes_password_only_with_the_current_password(): void
    {
        Sanctum::actingAs($this->customer);

        $this->postJson('/api/v1/customer/profile/password', [
            'current_password' => 'wrong-password',
            'password' => 'replacement-password-2026',
            'password_confirmation' => 'replacement-password-2026',
        ])->assertStatus(422)->assertJsonValidationErrors('current_password');

        $this->assertTrue(Hash::check('current-password-2026', $this->customer->fresh()->password));
    }

    public function test_password_change_rotates_sessions_and_never_returns_the_password(): void
    {
        $this->customer->createToken('old-session-one');
        $this->customer->createToken('old-session-two');
        Sanctum::actingAs($this->customer);

        $response = $this->postJson('/api/v1/customer/profile/password', [
            'current_password' => 'current-password-2026',
            'password' => 'replacement-password-2026',
            'password_confirmation' => 'replacement-password-2026',
        ])->assertOk()->assertJsonStructure(['data' => ['token', 'customer']]);

        $this->assertNotEmpty($response->json('data.token'));
        $this->assertArrayNotHasKey('password', $response->json('data.customer'));
        $this->assertTrue(Hash::check('replacement-password-2026', $this->customer->fresh()->password));
        // Two old tokens deleted, one replacement issued.
        $this->assertSame(1, $this->customer->tokens()->count());
    }

    public function test_confirmation_mismatch_and_short_password_are_rejected(): void
    {
        Sanctum::actingAs($this->customer);

        $this->postJson('/api/v1/customer/profile/password', [
            'current_password' => 'current-password-2026',
            'password' => 'short',
            'password_confirmation' => 'different',
        ])->assertStatus(422)->assertJsonValidationErrors(['password']);
    }

    public function test_customer_uploads_and_removes_a_profile_image(): void
    {
        Storage::fake('public');
        Sanctum::actingAs($this->customer);

        $response = $this->post('/api/v1/customer/profile/avatar', [
            'avatar' => UploadedFile::fake()->image('avatar.jpg', 200, 200),
        ], ['Accept' => 'application/json'])->assertOk();

        $path = $this->customer->fresh()->profile_photo_path;
        $this->assertNotNull($path);
        Storage::disk('public')->assertExists($path);
        $this->assertStringContainsString('/storage/'.$path, (string) $response->json('data.profile_photo_url'));

        $this->deleteJson('/api/v1/customer/profile/avatar')->assertOk();
        $this->assertNull($this->customer->fresh()->profile_photo_path);
        Storage::disk('public')->assertMissing($path);
    }

    public function test_invalid_or_oversized_images_are_rejected(): void
    {
        Storage::fake('public');
        Sanctum::actingAs($this->customer);

        $this->post('/api/v1/customer/profile/avatar', [
            'avatar' => UploadedFile::fake()->create('resume.pdf', 10, 'application/pdf'),
        ], ['Accept' => 'application/json'])->assertStatus(422)->assertJsonValidationErrors('avatar');

        $this->post('/api/v1/customer/profile/avatar', [
            'avatar' => UploadedFile::fake()->image('huge.jpg', 200, 200)->size(6000),
        ], ['Accept' => 'application/json'])->assertStatus(422)->assertJsonValidationErrors('avatar');

        $this->assertNull($this->customer->fresh()->profile_photo_path);
    }
}
