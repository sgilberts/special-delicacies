<?php

namespace Tests\Feature;

use App\Models\ChatConversation;
use App\Models\ChatMessage;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\RestaurantSettingSeeder;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * ENH-2/3/5/6/8/10 regression coverage:
 * safe menu deletion, permission-aware dashboard aggregation, CMS contact and
 * location fields, chat list payload and normalised public tracking.
 */
class AdminEnhancementsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private MenuCategory $category;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
        $this->seed(RestaurantSettingSeeder::class);

        $this->admin = User::factory()->create(['is_active' => true]);
        $this->admin->roles()->attach(Role::where('slug', 'super-admin')->firstOrFail());

        $this->category = MenuCategory::create([
            'name' => 'Main Courses',
            'slug' => 'main-courses',
            'is_active' => true,
        ]);
    }

    private function item(string $name = 'Jollof Rice'): MenuItem
    {
        return MenuItem::create([
            'category_id' => $this->category->id,
            'name' => $name,
            'slug' => Str::slug($name).'-'.Str::random(4),
            'price' => '45.00',
            'is_available' => true,
        ]);
    }

    private function order(array $overrides = []): Order
    {
        static $sequence = 0;
        $sequence++;

        return Order::create(array_merge([
            'order_number' => 'SD-20261203-'.str_pad((string) $sequence, 3, '0', STR_PAD_LEFT),
            'order_type' => Order::TYPE_PICKUP,
            'customer_name' => 'Test Guest',
            'customer_phone' => '0244000111',
            'customer_email' => 'guest@example.test',
            'status' => Order::STATUS_CONFIRMED,
            'subtotal' => '45.00',
            'delivery_fee' => '0.00',
            'total' => '45.00',
            'grand_total' => '45.00',
            'payment_method' => Order::PAYMENT_METHOD_CASH,
            'payment_status' => Order::PAYMENT_STATUS_PAID,
        ], $overrides));
    }

    public function test_menu_item_with_historical_order_reference_cannot_be_deleted(): void
    {
        Sanctum::actingAs($this->admin);
        $item = $this->item();
        $order = $this->order();
        OrderItem::create([
            'order_id' => $order->id,
            'menu_item_id' => $item->id,
            'item_name' => $item->name,
            'unit_price' => '45.00',
            'quantity' => 1,
            'line_total' => '45.00',
        ]);

        $this->deleteJson('/api/v1/admin/menu/items/'.$item->id)
            ->assertStatus(422)
            ->assertJsonPath('success', false);

        $this->assertDatabaseHas('menu_items', ['id' => $item->id]);
        $this->assertDatabaseHas('order_items', ['menu_item_id' => $item->id, 'item_name' => 'Jollof Rice']);
    }

    public function test_unreferenced_menu_item_can_be_deleted(): void
    {
        Sanctum::actingAs($this->admin);
        $item = $this->item('Seasonal Special');

        $this->deleteJson('/api/v1/admin/menu/items/'.$item->id)->assertOk()->assertJsonPath('success', true);
        $this->assertDatabaseMissing('menu_items', ['id' => $item->id]);
    }

    public function test_dashboard_analytics_uses_recorded_orders_and_hides_revenue_without_permission(): void
    {
        $order = $this->order();
        OrderItem::create([
            'order_id' => $order->id,
            'menu_item_id' => $this->item()->id,
            'item_name' => 'Jollof Rice',
            'unit_price' => '45.00',
            'quantity' => 2,
            'line_total' => '90.00',
        ]);

        Sanctum::actingAs($this->admin);
        $response = $this->getJson('/api/v1/admin/dashboard/analytics?days=7')->assertOk();
        $response->assertJsonPath('data.permissions.financials', true)
            ->assertJsonPath('data.kpis.total_orders', 1)
            ->assertJsonPath('data.top_items.0.name', 'Jollof Rice')
            ->assertJsonPath('data.top_items.0.quantity', 2);
        $this->assertCount(7, $response->json('data.sales_trend'));

        $viewerRole = Role::create(['name' => 'Orders Viewer', 'slug' => 'orders-viewer-'.Str::random(4)]);
        $viewerRole->givePermissionTo('orders.view');
        $viewer = User::factory()->create(['is_active' => true]);
        $viewer->roles()->attach($viewerRole);

        Sanctum::actingAs($viewer);
        $restricted = $this->getJson('/api/v1/admin/dashboard/analytics?days=7')->assertOk();
        $restricted->assertJsonPath('data.permissions.financials', false)
            ->assertJsonPath('data.kpis.paid_revenue', null);
        $this->assertNull($restricted->json('data.top_items.0.revenue'));
    }

    public function test_cms_contact_and_location_fields_reach_the_public_payload(): void
    {
        Sanctum::actingAs($this->admin);

        $this->putJson('/api/v1/admin/content', [
            'hero_title' => 'Special Delicacies',
            'hero_subtitle' => 'Fine Dining & Takeaway Experience',
            'restaurant_name' => 'Special Delicacies Accra',
            'restaurant_phone' => '+233 24 555 0101',
            'restaurant_email' => 'hello@special-delicacies.test',
            'restaurant_address' => '12 Test Avenue, Accra',
            'location_latitude' => '5.6037',
            'location_longitude' => '-0.1870',
            'location_description' => 'Opposite the garden entrance.',
            'social_instagram' => 'https://instagram.com/specialdelicacies',
            'footer_description' => 'Seasonal Ghanaian cooking.',
            'catering_intro' => 'Let us cater your next event.',
            'reservations_intro' => 'Book a table in seconds.',
        ])->assertOk()->assertJsonPath('success', true);

        $public = $this->getJson('/api/v1/content')->assertOk();
        $public->assertJsonPath('data.restaurant_phone', '+233 24 555 0101')
            ->assertJsonPath('data.location_latitude', '5.6037')
            ->assertJsonPath('data.location_longitude', '-0.1870')
            ->assertJsonPath('data.social_instagram', 'https://instagram.com/specialdelicacies')
            ->assertJsonPath('data.catering_intro', 'Let us cater your next event.')
            ->assertJsonPath('data.reservations_intro', 'Book a table in seconds.');
    }

    public function test_chat_list_includes_latest_message_without_a_messages_array(): void
    {
        Sanctum::actingAs($this->admin);

        $conversation = ChatConversation::create([
            'public_id' => (string) Str::uuid(),
            'visitor_key_hash' => Hash::make('visitor-key'),
            'visitor_name' => 'Ama Guest',
            'visitor_email' => 'ama@example.test',
            'status' => 'open',
            'last_message_at' => now(),
        ]);
        ChatMessage::create([
            'conversation_id' => $conversation->id,
            'author_kind' => 'visitor',
            'body' => 'Do you deliver to East Legon?',
            'message_type' => 'text',
        ]);

        $this->getJson('/api/v1/admin/chat/conversations')
            ->assertOk()
            ->assertJsonPath('data.0.visitor_name', 'Ama Guest')
            ->assertJsonPath('data.0.latest_message.body', 'Do you deliver to East Legon?');
    }

    public function test_public_tracking_normalises_case_and_whitespace_but_rejects_unknown_references(): void
    {
        $order = $this->order(['order_number' => 'SD-20261203-777']);

        $this->getJson('/api/v1/orders/track/'.rawurlencode(' sd-20261203-777 '))
            ->assertOk()
            ->assertJsonPath('data.order_number', $order->order_number);

        $this->getJson('/api/v1/orders/track/SD-20261203-999')->assertNotFound();
    }
}
