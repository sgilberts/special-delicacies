<?php

namespace Tests\Feature\Concerns;

use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\Role;
use App\Models\StockBatch;
use App\Models\StockCategory;
use App\Models\StockItem;
use App\Models\StockLocation;
use App\Models\StockMovement;
use App\Models\StockUnit;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Inventory\StockLedgerService;
use App\Services\Procurement\PurchaseOrderService;
use Illuminate\Support\Str;

/**
 * Phase 21 fixtures. Every helper goes through the real catalogue records seeded
 * by the migrations, so a test exercises the same units, categories and
 * locations the application uses.
 */
trait CreatesInventoryFixtures
{
    protected function superAdmin(): User
    {
        $user = User::factory()->create(['is_active' => true]);
        $user->roles()->attach(Role::where('slug', 'super-admin')->firstOrFail());

        return $user;
    }

    protected function staffWith(array $permissionSlugs): User
    {
        $role = Role::create([
            'name' => 'Inventory Role '.Str::random(6),
            'slug' => 'inventory-role-'.Str::random(8),
        ]);
        $role->permissions()->sync(\App\Models\Permission::whereIn('slug', $permissionSlugs)->pluck('id'));

        $user = User::factory()->create(['is_active' => true]);
        $user->roles()->attach($role);

        return $user;
    }

    protected function unit(string $code): StockUnit
    {
        return StockUnit::query()->where('code', $code)->firstOrFail();
    }

    protected function category(string $slug): StockCategory
    {
        return StockCategory::query()->where('slug', $slug)->firstOrFail();
    }

    protected function location(string $code): StockLocation
    {
        return StockLocation::query()->where('code', $code)->firstOrFail();
    }

    /**
     * @param  array<int, string>  $locationCodes
     */
    protected function item(array $overrides = [], array $locationCodes = ['main-store', 'kitchen-store']): StockItem
    {
        static $sequence = 0;
        $sequence++;

        $item = StockItem::create(array_merge([
            'sku' => 'ITM-'.$sequence.'-'.Str::upper(Str::random(4)),
            'name' => 'Test Ingredient '.$sequence,
            'stock_category_id' => $this->category('ingredients')->id,
            'base_unit_id' => $this->unit('g')->id,
            'is_active' => true,
        ], $overrides));

        foreach ($locationCodes as $code) {
            $item->locationSettings()->create([
                'stock_location_id' => $this->location($code)->id,
                'is_active' => true,
            ]);
        }

        return $item->refresh();
    }

    protected function supplier(array $overrides = []): Supplier
    {
        static $sequence = 0;
        $sequence++;

        return Supplier::create(array_merge([
            'code' => 'SUP-'.$sequence.'-'.Str::upper(Str::random(3)),
            'name' => 'Test Supplier '.$sequence,
            'email' => 'supplier'.$sequence.'@example.test',
            'is_active' => true,
        ], $overrides));
    }

    protected function batch(StockItem $item, StockLocation $location, string $reference, string $quantity, ?string $expiry = null): StockBatch
    {
        return StockBatch::create([
            'stock_item_id' => $item->id,
            'stock_location_id' => $location->id,
            'batch_reference' => $reference,
            'received_quantity' => 0,
            'remaining_quantity' => 0,
            'received_at' => now()->toDateString(),
            'expiry_date' => $expiry,
            'status' => StockBatch::STATUS_ACCEPTED,
        ]);
    }

    protected function postMovement(StockItem $item, StockLocation $location, string $type, string $quantity, ?User $actor = null, array $extra = []): StockMovement
    {
        return app(StockLedgerService::class)->post(array_merge([
            'item_id' => $item->id,
            'location_id' => $location->id,
            'movement_type' => $type,
            'quantity' => $quantity,
            'unit_id' => $item->base_unit_id,
            'reason' => 'Test movement',
        ], $extra), $actor ?? $this->superAdmin());
    }

    /** Approved purchase order with one line, created through the real service. */
    protected function approvedPurchaseOrder(StockItem $item, Supplier $supplier, string $quantity = '10.000', string $price = '2.5000'): PurchaseOrder
    {
        $order = app(PurchaseOrderService::class)->create($this->superAdmin(), [
            'supplier_id' => $supplier->id,
            'currency' => 'GHS',
            'lines' => [[
                'stock_item_id' => $item->id,
                'quantity' => $quantity,
                'unit_id' => $item->base_unit_id,
                'unit_price' => $price,
            ]],
        ]);

        $order = app(PurchaseOrderService::class)->submit($order, $this->superAdmin());

        return app(PurchaseOrderService::class)->approve($order, $this->superAdmin());
    }

    protected function orderLine(PurchaseOrder $order): PurchaseOrderLine
    {
        return $order->lines()->firstOrFail();
    }
}
