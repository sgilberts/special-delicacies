<?php

namespace Tests\Feature;

use App\Models\RestaurantTable;
use App\Models\Role;
use App\Models\TableQrCode;
use App\Models\User;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Server-side pagination, filtering and whitelisted sorting of the QR code register. */
class TableQrListingTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/admin/tables/qr';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
    }

    private function signIn(string $role = 'super-admin'): void
    {
        $user = User::factory()->create();
        $user->roles()->attach(Role::where('slug', $role)->firstOrFail());
        Sanctum::actingAs($user);
    }

    /** Every third code is revoked; capacity runs opposite to the table number. */
    private function codes(int $count): void
    {
        foreach (range(1, $count) as $number) {
            $table = RestaurantTable::create(['table_number' => sprintf('T-%03d', $number), 'capacity' => 200 - $number]);
            $revoked = $number % 3 === 0;
            $code = new TableQrCode;
            $code->forceFill([
                'restaurant_table_id' => $table->id,
                'token_hash' => hash('sha256', "token-{$number}"),
                'is_active' => ! $revoked,
                'revoked_at' => $revoked ? now() : null,
                'created_at' => now()->subMinutes($number),
            ])->save();
        }
    }

    public function test_default_page_holds_ten_records_with_accurate_metadata(): void
    {
        $this->signIn();
        $this->codes(23);

        $this->getJson(self::URL)->assertOk()
            ->assertJsonCount(10, 'data')
            ->assertJsonPath('meta', ['current_page' => 1, 'last_page' => 3, 'per_page' => 10, 'total' => 23])
            ->assertJsonPath('stats', ['total' => 23, 'active' => 16, 'revoked' => 7])
            ->assertJsonPath('data.0.table.table_number', 'T-001')
            ->assertJsonMissingPath('data.0.token_hash');

        $this->getJson(self::URL.'?page=3')->assertOk()->assertJsonCount(3, 'data');
    }

    /** @return array<string, array{int, int}> */
    public static function pageSizes(): array
    {
        return ['5' => [5, 21], '10' => [10, 11], '20' => [20, 6], '25' => [25, 5], '50' => [50, 3], '100' => [100, 2]];
    }

    #[DataProvider('pageSizes')]
    public function test_every_offered_page_size_is_honoured(int $size, int $lastPage): void
    {
        $this->signIn();
        $this->codes(103);

        $this->getJson(self::URL."?per_page={$size}")->assertOk()
            ->assertJsonCount($size, 'data')
            ->assertJsonPath('meta.per_page', $size)
            ->assertJsonPath('meta.last_page', $lastPage)
            ->assertJsonPath('meta.total', 103);

        $this->getJson(self::URL."?per_page={$size}&page={$lastPage}")->assertOk()
            ->assertJsonCount(103 - $size * ($lastPage - 1), 'data');
    }

    public function test_invalid_page_values_are_rejected(): void
    {
        $this->signIn();

        foreach (['0', '1', '15', '101', '-10', 'abc', '10.5', ''] as $size) {
            $this->getJson(self::URL.'?per_page='.$size)->assertUnprocessable()->assertJsonValidationErrors('per_page');
        }
        foreach (['0', '-1', 'abc'] as $page) {
            $this->getJson(self::URL.'?page='.$page)->assertUnprocessable()->assertJsonValidationErrors('page');
        }
    }

    public function test_sorting_accepts_only_offered_columns(): void
    {
        $this->signIn();
        $this->codes(12);

        $first = fn (string $query) => $this->getJson(self::URL.'?'.$query)->assertOk()->json('data.0.table.table_number');

        $this->assertSame('T-001', $first('sort=table&direction=asc'));
        $this->assertSame('T-012', $first('sort=table&direction=desc'));
        $this->assertSame('T-012', $first('sort=capacity&direction=asc'));
        $this->assertSame('T-012', $first('sort=generated_at&direction=asc'));

        foreach (['token_hash', 'id', 'table_number;drop table users', 'restaurant_tables.capacity'] as $column) {
            $this->getJson(self::URL.'?'.http_build_query(['sort' => $column]))
                ->assertUnprocessable()->assertJsonValidationErrors('sort');
        }
        $this->getJson(self::URL.'?sort=table&direction=sideways')
            ->assertUnprocessable()->assertJsonValidationErrors('direction');
    }

    public function test_pages_sorted_by_a_repeated_value_never_repeat_or_drop_a_record(): void
    {
        $this->signIn();
        $this->codes(23);

        $ids = [];
        foreach (range(1, 5) as $page) {
            $ids = [...$ids, ...$this->getJson(self::URL."?sort=status&direction=desc&per_page=5&page={$page}")->json('data.*.id')];
        }

        $this->assertCount(23, $ids);
        $this->assertCount(23, array_unique($ids));
    }

    public function test_filters_combine_with_pagination(): void
    {
        $this->signIn();
        $this->codes(23);

        $this->getJson(self::URL.'?is_active=0&per_page=5')->assertOk()
            ->assertJsonCount(5, 'data')
            ->assertJsonPath('meta.total', 7)
            ->assertJsonPath('meta.last_page', 2);
        $this->getJson(self::URL.'?search=T-01&is_active=1&sort=table&direction=asc')->assertOk()
            ->assertJsonPath('meta.total', 7)
            ->assertJsonPath('data.0.table.table_number', 'T-010');
    }

    public function test_the_register_still_requires_a_qr_permission(): void
    {
        $this->getJson(self::URL)->assertUnauthorized();

        $this->signIn('kitchen-staff');
        $this->getJson(self::URL)->assertForbidden();
    }
}
