<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\User;
use App\Services\TenantManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Laravel\Sanctum\Sanctum;
use RuntimeException;
use Tests\TestCase;

/**
 * Pendiente 5.10: unit of each merma row, unit costs with 6 decimals (purchases included), summary
 * columns of the close history, access to the history of closed orders and the --drop-legacy guards.
 */
class PendingMinorImprovementsTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    private User $owner;

    private User $cajero;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/gp-tests-'.uniqid();
        File::ensureDirectoryExists($this->dir);
        config(['tenancy.sqlite_path' => $this->dir, 'tenancy.driver' => 'sqlite']);
        $this->owner = User::factory()->create();
        $this->cajero = User::factory()->create();
        $this->admin = User::factory()->create();
    }

    protected function tearDown(): void
    {
        DB::purge('tenant');
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    private function business(string $type): Business
    {
        Sanctum::actingAs($this->owner);
        $slug = $this->postJson('/api/businesses', ['name' => ucfirst($type).' Uno', 'type' => $type, 'demo_data' => true])->assertCreated()->json('slug');
        $b = Business::where('slug', $slug)->firstOrFail();
        $b->users()->attach($this->cajero->id, ['role' => 'cajero']);
        $b->users()->attach($this->admin->id, ['role' => 'admin']);

        return $b;
    }

    private function api(Business $b, User $u, string $method, string $path, array $body = [])
    {
        Sanctum::actingAs($u);

        return $this->json($method, "/api/b/{$b->slug}/".$path, $body);
    }

    private function product(Business $b, int $id): array
    {
        return collect($this->api($b, $this->owner, 'GET', 'products')->json())->firstWhere('id', $id);
    }

    private function counts(Business $b, array $override = []): array
    {
        return collect($this->api($b, $this->owner, 'GET', 'products')->json())->filter(fn ($p) => $p['track_stock'] && $p['active'])
            ->map(fn ($p) => ['product_id' => $p['id'], 'counted' => $override[$p['id']] ?? $p['stock']])->values()->all();
    }

    private function flour(Business $b): array
    {
        return $this->api($b, $this->owner, 'POST', 'products', ['name' => 'Harina', 'price' => 0, 'cost' => 1.99, 'stock' => 10,
            'min_stock' => 1, 'is_ingredient' => true, 'unit' => 'kg'])->assertCreated()->json();
    }

    public function test_merma_rows_keep_the_unit_they_were_recorded_in_after_a_unit_change(): void
    {
        $b = $this->business('cafeteria');
        $flour = $this->flour($b);
        $this->api($b, $this->admin, 'POST', "products/{$flour['id']}/waste", ['quantity' => 0.5, 'reason' => 'breakage'])->assertCreated()
            ->assertJsonPath('unit', 'kg');

        $this->api($b, $this->admin, 'PUT', "products/{$flour['id']}", ['name' => 'Harina', 'price' => 0, 'cost' => 1.99, 'min_stock' => 1,
            'is_ingredient' => true, 'unit' => 'g'])->assertOk();
        $this->api($b, $this->admin, 'POST', "products/{$flour['id']}/waste", ['quantity' => 100, 'reason' => 'breakage'])->assertCreated();

        $res = $this->api($b, $this->admin, 'GET', 'inventory/waste')->assertOk()->json();
        $this->assertSame(['g', 'kg'], collect($res['items'])->pluck('unit')->all()); // newest first
        $units = collect($res['by_reason']['breakage']['units'])->keyBy('unit');
        $this->assertEqualsWithDelta(0.5, $units['kg']['quantity'], 0.0001);
        $this->assertEqualsWithDelta(100, $units['g']['quantity'], 0.0001);
    }

    public function test_a_kg_to_g_change_keeps_six_decimals_of_the_unit_cost(): void
    {
        $b = $this->business('restaurante');
        $flour = $this->flour($b);
        $updated = $this->api($b, $this->admin, 'PUT', "products/{$flour['id']}", ['name' => 'Harina', 'price' => 0, 'cost' => 1.99,
            'min_stock' => 1, 'is_ingredient' => true, 'unit' => 'g'])->assertOk()->json();
        $this->assertEqualsWithDelta(0.00199, $updated['cost'], 1e-9); // 4 decimals would have stored 0.0020

        $dish = collect($this->api($b, $this->owner, 'GET', 'products')->json())->first(fn ($p) => $p['send_to_kitchen'] && $p['recipe_cost'] === null);
        $recipe = $this->api($b, $this->admin, 'POST', 'recipes', ['product_id' => $dish['id'], 'items' => [
            ['ingredient_id' => $flour['id'], 'quantity' => 150, 'unit' => 'g']]])->assertCreated()->json();
        $this->assertEqualsWithDelta(0.2985, $recipe['cost'], 1e-9);
        $this->assertEqualsWithDelta(0.2985, $recipe['items'][0]['line_cost'], 1e-9);
    }

    public function test_purchase_items_accept_a_unit_cost_with_six_decimals(): void
    {
        $b = $this->business('restaurante');
        $flour = $this->flour($b);
        $purchase = $this->api($b, $this->admin, 'POST', 'purchases', ['update_cost' => true, 'items' => [
            ['product_id' => $flour['id'], 'quantity' => 1000, 'cost' => 0.001234],
        ]])->assertCreated()->json();

        $this->assertEqualsWithDelta(0.001234, $purchase['items'][0]['cost'], 1e-9);
        $this->assertEqualsWithDelta(1.23, $purchase['total'], 0.001);
        $this->assertEqualsWithDelta(0.001234, $this->product($b, $flour['id'])['cost'], 1e-9);
        $this->assertEqualsWithDelta(0.001234, $this->api($b, $this->admin, 'GET', 'purchases')->json('0.items.0.cost'), 1e-9);
    }

    public function test_the_close_history_reads_the_summary_columns_and_not_the_reports(): void
    {
        $b = $this->business('cafeteria');
        $shelf = collect($this->api($b, $this->owner, 'GET', 'products')->json())->first(fn ($p) => $p['track_stock'] && ! $p['is_ingredient']);
        $this->api($b, $this->cajero, 'POST', 'cash/open', ['opening_amount' => 100])->assertCreated();
        $this->api($b, $this->cajero, 'POST', 'cash/close', ['closing_amount' => 90,
            'counts' => $this->counts($b, [$shelf['id'] => $shelf['stock'] - 1])])->assertOk();

        DB::connection('tenant')->enableQueryLog();
        $row = $this->api($b, $this->admin, 'GET', 'cash/closes')->assertOk()->json('0');
        $sql = collect(DB::connection('tenant')->getQueryLog())->pluck('query')->filter(fn ($q) => str_contains($q, 'cash_sessions'));
        DB::connection('tenant')->disableQueryLog();

        $this->assertTrue($row['has_report']);
        $this->assertSame(1, $row['stock_shortages']);
        $this->assertSame(2, $row['debts_count']); // cash + stock shortage
        $this->assertEqualsWithDelta(10 + $shelf['price'], $row['debts_total'], 0.001);
        $this->assertFalse($row['skip_count']);
        $this->assertNotEmpty($sql);
        $this->assertTrue($sql->every(fn ($q) => ! str_contains($q, '"close_report"') && ! str_contains($q, '*')), $sql->implode("\n"));

        // the detail still returns the whole report
        $this->api($b, $this->admin, 'GET', "cash/closes/{$row['id']}")->assertOk()
            ->assertJsonPath('report.cash.difference', -10)->assertJsonCount(2, 'report.debts');
    }

    public function test_the_migration_backfills_merma_units_and_close_summaries_without_losing_rows(): void
    {
        $b = $this->business('cafeteria');
        $flour = $this->flour($b);
        $this->api($b, $this->admin, 'POST', "products/{$flour['id']}/waste", ['quantity' => 0.5, 'reason' => 'expired'])->assertCreated();
        $this->api($b, $this->cajero, 'POST', 'cash/open', ['opening_amount' => 50])->assertCreated();
        $this->api($b, $this->cajero, 'POST', 'cash/close', ['closing_amount' => 45, 'counts' => $this->counts($b)])->assertOk();

        // back to the schema before core/0018 (it is the last core migration of a cafetería)
        $tenants = app(TenantManager::class);
        $tenants->connectOwner($this->owner->fresh());
        $paths = [database_path('migrations/tenant/core'), database_path('migrations/tenant/tables')];
        $this->assertSame(0, Artisan::call('migrate:rollback', ['--database' => 'tenant', '--path' => $paths, '--realpath' => true, '--step' => 1, '--force' => true]));
        $tenant = DB::connection('tenant');
        $this->assertFalse($tenant->getSchemaBuilder()->hasColumn('wastes', 'unit'));
        $this->assertFalse($tenant->getSchemaBuilder()->hasColumn('cash_sessions', 'has_close_report'));
        $wastes = $tenant->table('wastes')->count();

        $tenants->migrate($this->owner->fresh(), connect: false);

        // the table rebuild that changes products.cost (sqlite) does not cascade into the rows that point at products
        $this->assertSame($wastes, $tenant->table('wastes')->count());
        $this->assertSame($flour['id'], (int) $tenant->table('wastes')->where('reason', 'expired')->value('product_id'));
        $this->assertSame('kg', $tenant->table('wastes')->where('reason', 'expired')->value('unit'));
        $session = $tenant->table('cash_sessions')->whereNotNull('closed_at')->first();
        $this->assertTrue((bool) $session->has_close_report);
        $this->assertSame(1, (int) $session->close_debts_count);
        $this->assertEqualsWithDelta(5, (float) $session->close_debts_total, 0.001);
        $this->assertSame(0, (int) $session->close_stock_shortages);

        $this->api($b, $this->admin, 'GET', 'cash/closes')->assertOk()
            ->assertJsonPath('0.has_report', true)->assertJsonPath('0.debts_count', 1);
    }

    public function test_the_close_detail_lists_the_orders_closed_in_the_shift_and_their_history_is_admin_only(): void
    {
        $b = $this->business('cantina');
        $shelf = collect($this->api($b, $this->owner, 'GET', 'products')->json())->first(fn ($p) => $p['track_stock'] && ! $p['is_ingredient']);
        $this->api($b, $this->cajero, 'POST', 'cash/open', ['opening_amount' => 100])->assertCreated();
        $paid = $this->api($b, $this->cajero, 'POST', 'orders', ['type' => 'counter', 'items' => [['product_id' => $shelf['id'], 'quantity' => 1]],
            'pay' => ['payment_method' => 'cash', 'amount_received' => 999]])->assertCreated()->json();
        $cancelled = $this->api($b, $this->cajero, 'POST', 'orders', ['type' => 'counter', 'items' => [['product_id' => $shelf['id'], 'quantity' => 1]]])
            ->assertCreated()->json();
        $this->api($b, $this->cajero, 'POST', "orders/{$cancelled['id']}/cancel", [])->assertOk();
        $id = $this->api($b, $this->cajero, 'POST', 'cash/close', ['closing_amount' => 100 + $shelf['price'], 'counts' => $this->counts($b)])
            ->assertOk()->json('session.id');

        $orders = collect($this->api($b, $this->admin, 'GET', "cash/closes/{$id}")->assertOk()->json('orders'))->keyBy('id');
        $this->assertSame('paid', $orders[$paid['id']]['status']);
        $this->assertSame('cash', $orders[$paid['id']]['payment_method']);
        $this->assertSame('cancelled', $orders[$cancelled['id']]['status']);

        $this->api($b, $this->admin, 'GET', "orders/{$paid['id']}/events")->assertOk()->assertJsonPath('order.status', 'paid');
        $this->api($b, $this->cajero, 'GET', "orders/{$paid['id']}/events")->assertForbidden();
        $this->api($b, $this->cajero, 'GET', "cash/closes/{$id}")->assertForbidden();
    }

    public function test_drop_legacy_refuses_unsafe_database_names(): void
    {
        $tenants = app(TenantManager::class);
        $business = new Business(['slug' => 'viejo']);

        foreach ([['mysql', 'gp_viejo`; DROP DATABASE x; --'], ['pgsql', 'gp viejo'], ['pgsql', 'postgres'], ['sqlsrv', 'gp_viejo']] as [$driver, $name]) {
            $business->forceFill(['db_driver' => $driver, 'db_name' => $name]);
            try {
                $tenants->dropLegacy($business);
                $this->fail("Se aceptó {$driver}:{$name}");
            } catch (RuntimeException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
    }

    public function test_an_old_database_named_like_the_owners_one_is_never_copied_into_itself_nor_dropped(): void
    {
        $b = $this->business('cafeteria');
        $ownerDb = $this->owner->fresh()->db_name;
        $path = app(TenantManager::class)->sqlitePath($ownerDb);
        // an old business whose slug produced the same name as the owner's database
        $old = Business::create([
            'name' => 'Viejo', 'slug' => 'owner-'.$this->owner->id, 'type' => 'cantina', 'db_driver' => 'sqlite', 'db_name' => $ownerDb,
            'modules' => ['pos', 'products', 'inventory', 'cash', 'reports'], 'currency' => 'USD', 'status' => 'active',
            'owner_id' => $this->owner->id, 'port' => 5390,
        ]);

        $this->artisan('gp:consolidate', ['slug' => $old->slug, '--drop-legacy' => true, '--force' => true])
            ->expectsOutputToContain('mismo nombre que la BD del dueño')->assertExitCode(1);
        $this->assertSame($ownerDb, $old->fresh()->db_name);

        try {
            app(TenantManager::class)->dropLegacy($old);
            $this->fail('Se borró la BD del dueño');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('no se borra', $e->getMessage());
        }
        $this->assertFileExists($path);
        $this->api($b, $this->owner, 'GET', 'products')->assertOk();
    }
}
