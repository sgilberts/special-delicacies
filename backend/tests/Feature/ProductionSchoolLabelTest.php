<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\PaymentTransaction;
use App\Models\ProductionJob;
use App\Models\ProductionJobItem;
use App\Models\SchoolMealOrderItem;
use App\Models\User;
use App\Services\ProductionJobService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Concerns\CreatesProductionFixtures;
use Tests\TestCase;

/**
 * Phase 17 (P17.6) — school meal labels and packaging verification.
 */
class ProductionSchoolLabelTest extends TestCase
{
    use RefreshDatabase, CreatesProductionFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\RoleAndPermissionSeeder::class);
    }

    private function packer(): User
    {
        return $this->productionStaff([
            'production.view', 'production.update_status', 'production.view_dietary_warnings',
            'production.acknowledge_safety_warnings', 'production.packaging.view',
            'production.packaging.manage', 'production.packaging.verify',
            'production.labels.generate', 'production.labels.reprint',
            // Module scope: this packer works the school kitchen.
            'school_orders.production.view',
        ]);
    }

    private function readyForPackaging(ProductionJob $job): void
    {
        $this->patchJson("/api/v1/admin/production/{$job->id}/status", ['status' => ProductionJob::STATUS_ACCEPTED])->assertOk();
        $this->patchJson("/api/v1/admin/production/{$job->id}/status", ['status' => ProductionJob::STATUS_PREPARING])->assertOk();
        $this->postJson("/api/v1/admin/production/{$job->id}/acknowledge", [])->assertOk();
        $this->patchJson("/api/v1/admin/production/{$job->id}/status", ['status' => ProductionJob::STATUS_PREPARATION_COMPLETED])->assertOk();
        $this->patchJson("/api/v1/admin/production/{$job->id}/status", ['status' => ProductionJob::STATUS_QUALITY_CHECK])->assertOk();
        $this->postJson("/api/v1/admin/production/{$job->id}/quality-check", ['passed' => true])->assertOk();
        $this->patchJson("/api/v1/admin/production/{$job->id}/status", ['status' => ProductionJob::STATUS_READY_FOR_PACKAGING])->assertOk();
    }

    public function test_a_label_is_built_from_the_accepted_snapshot_without_contact_details(): void
    {
        Sanctum::actingAs($this->packer());
        $school = $this->productionSchoolOrder();
        $job = app(ProductionJobService::class)->generateForSchool($school)[0];

        $items = $this->postJson("/api/v1/admin/production/{$job->id}/labels", [])->assertOk()->json('data');
        $this->assertCount(1, $items);
        $itemId = $items[0]['id'];

        $label = $this->getJson("/api/v1/admin/production/{$job->id}/labels/{$itemId}")->assertOk()->json('data');

        $this->assertSame($job->reference, $label['production_reference']);
        $this->assertSame($school->reference, $label['batch_reference']);
        $this->assertSame('Ridge School', $label['school_or_organisation']);
        $this->assertSame('Primary 3', $label['class_or_group']);
        $this->assertSame('Jollof Rice with Chicken', $label['meal_description']);
        $this->assertSame(12, $label['quantity']);
        $this->assertSame('peanuts', $label['allergens'][0]);
        $this->assertTrue($label['safety_critical']);
        $this->assertNotNull($label['delivery_date']);
        $this->assertStringStartsWith('LBL-'.$job->reference, $label['label_code']);
        $this->assertStringContainsString('must verify ingredients', $label['notice']);

        // Privacy: no contact details, address or student personal data beyond the
        // approved identifier.
        $serialised = json_encode($label);
        foreach (['0244000444', 'School Coordinator', 'Junior Block', 'email'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $serialised);
        }
    }

    public function test_batch_generation_issues_one_label_per_package_line(): void
    {
        Sanctum::actingAs($this->packer());
        $school = $this->productionSchoolOrder();
        $day = $school->days->first();
        SchoolMealOrderItem::create([
            'school_meal_order_day_id' => $day->id,
            'item_name' => 'Vegetable Rice',
            'meal_type' => 'lunch',
            'unit_price' => '25.00',
            'quantity' => 3,
            'line_total' => '75.00',
            'dietary_profile' => SchoolMealOrderItem::DIETARY_VEGETARIAN,
            'position' => 2,
        ]);

        $job = app(ProductionJobService::class)->generateForSchool($school->fresh(['days.items']))[0];
        $this->assertCount(2, $job->items);

        $items = $this->postJson("/api/v1/admin/production/{$job->id}/labels", [])->assertOk()->json('data');
        $this->assertCount(2, $items);
        $this->assertCount(2, collect($items)->pluck('label_code')->unique());
    }

    public function test_a_school_batch_cannot_be_packaged_while_labels_are_missing(): void
    {
        Sanctum::actingAs($this->packer());
        $job = app(ProductionJobService::class)->generateForSchool($this->productionSchoolOrder())[0];

        $this->readyForPackaging($job);
        $this->postJson("/api/v1/admin/production/{$job->id}/packaging/start")->assertOk();

        // A label check cannot be verified before a label exists.
        $item = $job->fresh()->items->first();
        $this->postJson("/api/v1/admin/production/{$job->id}/packaging/items/{$item->id}/verify", [
            'checks' => ['label'],
        ])->assertStatus(422);

        // A full package verification also fails while the label is missing.
        $this->postJson("/api/v1/admin/production/{$job->id}/packaging/items/{$item->id}/verify")
            ->assertStatus(422);

        $this->patchJson("/api/v1/admin/production/{$job->id}/status", ['status' => ProductionJob::STATUS_PACKAGED])
            ->assertStatus(422);

        $this->postJson("/api/v1/admin/production/{$job->id}/labels", [])->assertOk();

        $this->postJson("/api/v1/admin/production/{$job->id}/packaging/items/{$item->id}/verify")->assertOk();

        $this->patchJson("/api/v1/admin/production/{$job->id}/status", ['status' => ProductionJob::STATUS_PACKAGED])
            ->assertOk();
    }

    public function test_package_verification_records_each_check_in_the_audit_trail(): void
    {
        Sanctum::actingAs($this->packer());
        $job = app(ProductionJobService::class)->generateForSchool($this->productionSchoolOrder())[0];
        $this->readyForPackaging($job);
        $this->postJson("/api/v1/admin/production/{$job->id}/labels", [])->assertOk();
        $this->postJson("/api/v1/admin/production/{$job->id}/packaging/start")->assertOk();

        $item = $job->fresh()->items->first();
        $this->postJson("/api/v1/admin/production/{$job->id}/packaging/items/{$item->id}/verify", [
            'checks' => ['meal', 'subject', 'quantity', 'label', 'dietary', 'batch'],
            'note' => 'Checked against the batch sheet',
        ])->assertOk();

        $this->assertSame(6, $job->fresh()->packageChecks()->where('production_job_item_id', $item->id)->count());
        $this->assertNotNull($job->fresh()->items->first()->package_verified_at);
    }

    public function test_reprinting_a_label_creates_no_order_job_or_financial_record(): void
    {
        Sanctum::actingAs($this->packer());
        $job = app(ProductionJobService::class)->generateForSchool($this->productionSchoolOrder())[0];
        $item = $job->fresh()->items->first();
        $this->postJson("/api/v1/admin/production/{$job->id}/labels", [])->assertOk();

        $ordersBefore = Order::query()->count();
        $jobsBefore = ProductionJob::query()->count();
        $paymentsBefore = PaymentTransaction::query()->count();

        $this->postJson("/api/v1/admin/production/{$job->id}/labels/reprint", ['item_ids' => [$item->id]])->assertOk();

        $this->assertSame($ordersBefore, Order::query()->count());
        $this->assertSame($jobsBefore, ProductionJob::query()->count());
        $this->assertSame($paymentsBefore, PaymentTransaction::query()->count());
        $this->assertSame(2, (int) $job->fresh()->items->first()->label_issue_count);
        $this->assertSame(1, $job->events()->where('event_type', 'label_reprinted')->count());
    }

    public function test_reprinting_requires_an_already_issued_label(): void
    {
        Sanctum::actingAs($this->packer());
        $job = app(ProductionJobService::class)->generateForSchool($this->productionSchoolOrder())[0];
        $item = $job->fresh()->items->first();

        $this->postJson("/api/v1/admin/production/{$job->id}/labels/reprint", ['item_ids' => [$item->id]])
            ->assertStatus(422);
    }

    public function test_label_access_requires_the_packaging_permission(): void
    {
        $job = app(ProductionJobService::class)->generateForSchool($this->productionSchoolOrder())[0];
        $item = $job->fresh()->items->first();

        $delivery = $this->productionStaff(['production.view', 'delivery.dispatch.view']);
        Sanctum::actingAs($delivery);

        $this->getJson("/api/v1/admin/production/{$job->id}/labels/{$item->id}")->assertStatus(403);
        $this->postJson("/api/v1/admin/production/{$job->id}/labels", [])->assertStatus(403);
    }

    public function test_an_already_issued_label_is_not_changed_by_a_later_source_edit(): void
    {
        Sanctum::actingAs($this->packer());
        $school = $this->productionSchoolOrder();
        $job = app(ProductionJobService::class)->generateForSchool($school)[0];
        $item = $job->fresh()->items->first();
        $this->postJson("/api/v1/admin/production/{$job->id}/labels", [])->assertOk();

        $labelBefore = $this->getJson("/api/v1/admin/production/{$job->id}/labels/{$item->id}")->json('data');

        SchoolMealOrderItem::query()->firstOrFail()->forceFill(['item_name' => 'Changed After Issuing'])->save();

        $labelAfter = $this->getJson("/api/v1/admin/production/{$job->id}/labels/{$item->id}")->json('data');
        $this->assertSame($labelBefore['meal_description'], $labelAfter['meal_description']);
        $this->assertSame('Jollof Rice with Chicken', $labelAfter['meal_description']);
    }
}
