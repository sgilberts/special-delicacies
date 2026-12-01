<?php

namespace Tests\Feature\Concerns;

use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\ProductionJob;
use App\Models\ProductionJobItem;
use App\Models\Recipe;
use App\Models\RecipeCategory;
use App\Models\RecipeVersion;
use App\Models\User;
use App\Services\Recipes\RecipeService;
use App\Services\Recipes\RecipeVersionService;
use Illuminate\Support\Str;

/** Phase 22 fixtures built on the real Phase 21 catalogue and services. */
trait CreatesRecipeFixtures
{
    protected function recipeCategory(): RecipeCategory
    {
        return RecipeCategory::query()->orderBy('id')->firstOrFail();
    }

    protected function menuItem(string $name = 'Jollof Rice', string $price = '10.00'): MenuItem
    {
        $category = MenuCategory::query()->firstOrCreate(
            ['slug' => 'phase-22-test-menu'],
            ['name' => 'Phase 22 Test Menu', 'is_active' => true]
        );

        return MenuItem::create([
            'category_id' => $category->id,
            'name' => $name,
            'slug' => Str::slug($name).'-'.Str::lower(Str::random(6)),
            'price' => $price,
            'is_available' => true,
        ]);
    }

    protected function recipeFor(MenuItem $menuItem, ?User $actor = null, array $overrides = []): Recipe
    {
        return app(RecipeService::class)->create($actor ?? $this->superAdmin(), array_merge([
            'name' => 'Recipe for '.$menuItem->name,
            'recipe_category_id' => $this->recipeCategory()->id,
            'menu_item_id' => $menuItem->id,
        ], $overrides));
    }

    /**
     * Fill, submit and approve a recipe version through the real services.
     *
     * @param  array<int, array<string, mixed>>  $ingredients
     */
    protected function approveVersion(RecipeVersion $version, array $ingredients, array $extra = []): RecipeVersion
    {
        $service = app(RecipeVersionService::class);
        $author = User::query()->find($version->author_id) ?? $this->superAdmin();

        $service->saveDraft($version, $author, array_merge([
            'yield_quantity' => '5.000',
            'yield_unit_id' => $this->unit('kg')->id,
            'portion_count' => 10,
            'ingredients' => $ingredients,
        ], $extra));

        $service->submit($version->refresh(), $author);

        return $service->approve($version->refresh(), $this->staffWith(['recipes.approve']));
    }

    protected function ingredient(int $stockItemId, string $quantity, string $unitCode = 'g', ?string $note = null): array
    {
        return [
            'stock_item_id' => $stockItemId,
            'quantity' => $quantity,
            'unit_id' => $this->unit($unitCode)->id,
            'preparation_note' => $note,
        ];
    }

    protected function confirmedOrder(string $menuItemName, int $quantity, string $status = Order::STATUS_CONFIRMED): Order
    {
        $order = Order::create([
            'order_number' => 'SD-20261204-RCP'.Str::upper(Str::random(5)),
            'order_type' => Order::TYPE_PICKUP,
            'customer_name' => 'Recipe Test Guest',
            'customer_phone' => '0244000999',
            'status' => $status,
            'subtotal' => '10.00',
            'delivery_fee' => '0.00',
            'total' => '10.00',
            'grand_total' => '10.00',
            'payment_method' => Order::PAYMENT_METHOD_CASH,
            'payment_status' => Order::PAYMENT_STATUS_PENDING,
        ]);

        OrderItem::create([
            'order_id' => $order->id,
            'menu_item_id' => MenuItem::query()->where('name', $menuItemName)->value('id'),
            'item_name' => $menuItemName,
            'unit_price' => '10.00',
            'quantity' => $quantity,
            'line_total' => '10.00',
        ]);

        return $order;
    }

    protected function productionJob(string $itemName, int $quantity, string $status = ProductionJob::STATUS_PREPARING): ProductionJob
    {
        $job = ProductionJob::create([
            'reference' => 'PJ-RCP-'.Str::upper(Str::random(6)),
            'source_type' => ProductionJob::SOURCE_ORDER,
            'source_id' => random_int(100000, 999999),
            'source_reference' => 'RCP-'.Str::upper(Str::random(4)),
            'fulfilment_method' => ProductionJob::FULFILMENT_PICKUP,
            'status' => $status,
        ]);

        ProductionJobItem::create([
            'production_job_id' => $job->id,
            'source_item_type' => 'order_item',
            'source_item_id' => random_int(1, 999999),
            'position' => 1,
            'item_name' => $itemName,
            'quantity' => $quantity,
        ]);

        return $job;
    }
}
