<?php

namespace Tests\Feature;

use App\Models\SeatingArea;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Concerns\CreatesReservationFixtures;
use Tests\TestCase;

/** Phase 28 — seating-area imagery on the existing public media disk. */
class SeatingAreaImageTest extends TestCase
{
    use RefreshDatabase, CreatesReservationFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
    }

    private function image(string $name = 'terrace.jpg'): UploadedFile
    {
        if (! function_exists('imagecreatetruecolor')) {
            $this->markTestSkipped('The GD extension is required to build a fake image upload.');
        }

        return UploadedFile::fake()->image($name, 800, 600);
    }

    public function test_staff_can_upload_an_image_with_a_new_seating_area(): void
    {
        Sanctum::actingAs($this->staffWith(['reservations.resources.manage']));

        $response = $this->post('/api/v1/admin/seating-areas', [
            'name' => 'Garden Terrace',
            'capacity' => 24,
            'image' => $this->image(),
        ], ['Accept' => 'application/json'])->assertCreated();

        $area = SeatingArea::findOrFail($response->json('data.id'));
        $this->assertNotNull($area->image_path);
        Storage::disk('public')->assertExists($area->image_path);
        $this->assertStringContainsString($area->image_path, (string) $response->json('data.image_url'));
    }

    public function test_a_non_image_file_is_rejected(): void
    {
        Sanctum::actingAs($this->staffWith(['reservations.resources.manage']));

        $this->post('/api/v1/admin/seating-areas', [
            'name' => 'Back Office',
            'image' => UploadedFile::fake()->create('notes.txt', 4, 'text/plain'),
        ], ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['image']);

        $this->assertSame(0, SeatingArea::count());
    }

    public function test_replacing_an_image_removes_the_previous_file(): void
    {
        Sanctum::actingAs($this->staffWith(['reservations.resources.manage']));

        $area = SeatingArea::create([
            'name' => 'Courtyard',
            'capacity' => 12,
            'image_path' => 'seating-areas/old.jpg',
            'is_active' => true,
            'is_bookable' => true,
        ]);
        Storage::disk('public')->put('seating-areas/old.jpg', 'old');

        $this->post("/api/v1/admin/seating-areas/{$area->id}", [
            '_method' => 'PUT',
            'image' => $this->image('courtyard.jpg'),
        ], ['Accept' => 'application/json'])->assertOk();

        $fresh = $area->fresh();
        $this->assertNotSame('seating-areas/old.jpg', $fresh->image_path);
        Storage::disk('public')->assertMissing('seating-areas/old.jpg');
        Storage::disk('public')->assertExists($fresh->image_path);
    }

    public function test_an_image_can_be_removed_without_deleting_the_area(): void
    {
        Sanctum::actingAs($this->staffWith(['reservations.resources.manage']));

        $area = SeatingArea::create([
            'name' => 'VIP Suite',
            'capacity' => 8,
            'image_path' => 'seating-areas/vip.jpg',
            'is_active' => true,
            'is_bookable' => true,
        ]);
        Storage::disk('public')->put('seating-areas/vip.jpg', 'image');

        $this->deleteJson("/api/v1/admin/seating-areas/{$area->id}/image")->assertOk();

        $this->assertNull($area->fresh()->image_path);
        Storage::disk('public')->assertMissing('seating-areas/vip.jpg');
        $this->assertDatabaseHas('seating_areas', ['id' => $area->id]);
    }

    public function test_staff_without_the_resource_permission_cannot_upload(): void
    {
        Sanctum::actingAs($this->staffWith(['orders.view']));

        $this->post('/api/v1/admin/seating-areas', [
            'name' => 'Nope',
            'image' => $this->image(),
        ], ['Accept' => 'application/json'])->assertForbidden();
    }

    public function test_the_admin_index_reports_searchable_counts(): void
    {
        Sanctum::actingAs($this->staffWith(['reservations.view']));
        $this->seatingArea('Indoor Dining', 20);
        $this->seatingArea('Garden', 12, ['is_active' => false]);

        $response = $this->getJson('/api/v1/admin/seating-areas?search=indoor')->assertOk();

        $this->assertCount(1, $response->json('data'));
        $this->assertSame(2, $response->json('meta.counts.total'));
        $this->assertSame(1, $response->json('meta.counts.active'));
        $this->assertSame(1, $response->json('meta.counts.inactive'));
    }
}
