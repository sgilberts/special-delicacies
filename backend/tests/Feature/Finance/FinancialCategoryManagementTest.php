<?php

namespace Tests\Feature\Finance;

use App\Models\AdminAuditLog;
use App\Models\FinancialCategory;
use App\Models\FinancialCategoryEvent;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Phase 25.2 — income and expense category management.
 */
class FinancialCategoryManagementTest extends TestCase
{
    use RefreshDatabase;

    private User $incomeManager;
    private User $expenseManager;
    private User $viewer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->incomeManager = $this->staffWith([
            'financials.categories.view',
            'financials.categories.income.manage',
        ]);

        $this->expenseManager = $this->staffWith([
            'financials.categories.view',
            'financials.categories.expense.manage',
        ]);

        $this->viewer = $this->staffWith(['financials.categories.view']);
    }

    public function test_an_income_category_is_created_with_history_and_audit(): void
    {
        Sanctum::actingAs($this->incomeManager);

        $this->postJson('/api/v1/admin/financials/categories', [
            'category_type' => 'income',
            'code' => 'restaurant-sales',
            'name' => 'Restaurant sales',
            'description' => 'Dine-in and takeaway sales',
        ])->assertCreated()->assertJsonPath('data.code', 'RESTAURANT-SALES');

        $category = FinancialCategory::firstOrFail();
        $this->assertSame('income', $category->category_type);
        $this->assertTrue($category->is_active);
        $this->assertFalse($category->is_system);

        $this->assertSame(1, FinancialCategoryEvent::where('action', 'created')->count());
        $this->assertTrue(AdminAuditLog::where('action', 'financial_category.created')->exists());
    }

    public function test_duplicate_codes_are_rejected_case_insensitively(): void
    {
        Sanctum::actingAs($this->incomeManager);
        $payload = ['category_type' => 'income', 'code' => 'catering', 'name' => 'Catering'];

        $this->postJson('/api/v1/admin/financials/categories', $payload)->assertCreated();
        $this->postJson('/api/v1/admin/financials/categories', $payload)->assertStatus(422);
        $this->postJson('/api/v1/admin/financials/categories', [
            'category_type' => 'income', 'code' => 'CATERING', 'name' => 'Catering again',
        ])->assertStatus(422);

        $this->assertSame(1, FinancialCategory::count());
    }

    public function test_the_same_code_may_exist_once_per_category_type(): void
    {
        Sanctum::actingAs($this->incomeManager);
        $this->postJson('/api/v1/admin/financials/categories', [
            'category_type' => 'income', 'code' => 'DELIVERY', 'name' => 'Delivery income',
        ])->assertCreated();

        Sanctum::actingAs($this->expenseManager);
        $this->postJson('/api/v1/admin/financials/categories', [
            'category_type' => 'expense', 'code' => 'DELIVERY', 'name' => 'Delivery expense',
        ])->assertCreated();

        $this->assertSame(2, FinancialCategory::count());
    }

    public function test_an_income_manager_cannot_manage_expense_categories(): void
    {
        Sanctum::actingAs($this->incomeManager);

        $this->postJson('/api/v1/admin/financials/categories', [
            'category_type' => 'expense', 'code' => 'UTILITIES', 'name' => 'Utilities',
        ])->assertForbidden();

        $this->assertSame(0, FinancialCategory::count());
    }

    public function test_deactivation_preserves_the_category_and_its_history(): void
    {
        Sanctum::actingAs($this->incomeManager);
        $id = $this->postJson('/api/v1/admin/financials/categories', [
            'category_type' => 'income', 'code' => 'CORPORATE', 'name' => 'Corporate meals',
        ])->json('data.id');

        $this->postJson("/api/v1/admin/financials/categories/{$id}/active", [
            'is_active' => false, 'reason' => 'No longer offered',
        ])->assertOk()->assertJsonPath('data.is_active', false);

        $category = FinancialCategory::findOrFail($id);
        $this->assertFalse($category->is_active);
        $this->assertSame(['created', 'deactivated'], FinancialCategoryEvent::orderBy('id')->pluck('action')->all());

        $this->getJson("/api/v1/admin/financials/categories/{$id}")
            ->assertOk()
            ->assertJsonPath('data.category.is_active', false)
            ->assertJsonCount(2, 'data.events');
    }

    public function test_editing_records_the_previous_values(): void
    {
        Sanctum::actingAs($this->incomeManager);
        $id = $this->postJson('/api/v1/admin/financials/categories', [
            'category_type' => 'income', 'code' => 'SCHOOL', 'name' => 'School meals',
        ])->json('data.id');

        $this->patchJson("/api/v1/admin/financials/categories/{$id}", [
            'name' => 'School meal programme', 'reason' => 'Corrected naming',
        ])->assertOk()->assertJsonPath('data.name', 'School meal programme');

        $event = FinancialCategoryEvent::where('action', 'updated')->firstOrFail();
        $this->assertSame('School meals', $event->old_values['name']);
        $this->assertSame('School meal programme', $event->new_values['name']);
    }

    public function test_category_access_requires_a_permission(): void
    {
        $plain = User::factory()->create(['is_active' => true]);
        Sanctum::actingAs($plain);

        $this->getJson('/api/v1/admin/financials/categories')->assertForbidden();
        $this->postJson('/api/v1/admin/financials/categories', [
            'category_type' => 'income', 'code' => 'X', 'name' => 'X',
        ])->assertForbidden();
    }

    public function test_a_view_only_user_cannot_create_a_category(): void
    {
        Sanctum::actingAs($this->viewer);

        $this->getJson('/api/v1/admin/financials/categories')->assertOk();
        $this->postJson('/api/v1/admin/financials/categories', [
            'category_type' => 'income', 'code' => 'OTHER', 'name' => 'Other',
        ])->assertForbidden();
    }

    private function staffWith(array $permissions): User
    {
        $role = Role::create([
            'name' => 'Finance '.uniqid(),
            'slug' => 'finance-'.uniqid(),
        ]);
        $role->permissions()->sync(Permission::whereIn('slug', $permissions)->pluck('id'));

        $user = User::factory()->create(['is_active' => true]);
        $user->roles()->attach($role);

        return $user;
    }
}
