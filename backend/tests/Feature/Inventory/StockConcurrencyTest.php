<?php

namespace Tests\Feature\Inventory;

use App\Models\StockItem;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\CreatesInventoryFixtures;
use Tests\TestCase;

/**
 * Phase 21 (S6/P21.2) — MySQL row-locking evidence.
 *
 * This class uses DatabaseMigrations (not RefreshDatabase) because a row written
 * inside the test's own open transaction is invisible to a second connection, so
 * it could not prove anything about locking. The data here is committed first,
 * exactly as it is in the application.
 *
 * Only runs against the disposable MySQL test database; SQLite cannot provide
 * this evidence and the suite reports it as skipped rather than passing.
 */
class StockConcurrencyTest extends TestCase
{
    use CreatesInventoryFixtures, DatabaseMigrations;

    /**
     * This class migrates a real database and commits rows, so it runs only in a
     * dedicated MySQL process (BASE44_MYSQL_CONCURRENCY=1). Keeping it out of the
     * shared suite prevents it from committing data another test can see.
     */
    protected function setUpTraits()
    {
        $mysql = DB::connection()->getDriverName() === 'mysql';
        $enabled = getenv('BASE44_MYSQL_CONCURRENCY') === '1';

        if (! $mysql || ! $enabled) {
            $this->markTestSkipped('MySQL concurrency evidence runs in its own process: BASE44_MYSQL_CONCURRENCY=1.');
        }

        return parent::setUpTraits();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
    }

    public function test_the_item_row_lock_blocks_a_second_writer(): void
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('Row-level locking is verified only against the disposable MySQL 8.4 database.');
        }

        $item = $this->item();

        config([
            'database.connections.mysql_probe' => config('database.connections.mysql'),
        ]);

        $probe = DB::connection('mysql_probe');
        $probe->statement('SET SESSION innodb_lock_wait_timeout = 1');

        DB::beginTransaction();
        StockItem::query()->lockForUpdate()->findOrFail($item->id);

        $blocked = false;

        try {
            $probe->transaction(function () use ($probe, $item): void {
                $probe->table('stock_items')->where('id', $item->id)->lockForUpdate()->first();
            });
        } catch (QueryException $exception) {
            $blocked = str_contains($exception->getMessage(), 'Lock wait timeout')
                || str_contains($exception->getMessage(), 'Deadlock');
        } finally {
            DB::rollBack();
        }

        $this->assertTrue($blocked, 'A second connection acquired the item row while the first transaction held it.');
    }

    public function test_quantity_columns_keep_three_decimals_on_mysql(): void
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('Decimal precision is verified only against the disposable MySQL 8.4 database.');
        }

        $item = $this->item();
        $movement = $this->postMovement($item, $this->location('main-store'), 'opening_balance', '0.125');

        $raw = DB::table('stock_movements')->where('id', $movement->id)->first();

        $this->assertSame('0.125', (string) $raw->base_quantity);
    }
}
