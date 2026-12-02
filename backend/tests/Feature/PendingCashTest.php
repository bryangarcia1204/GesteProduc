<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\Tenant\CashSession;
use App\Models\Tenant\StaffDebt;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Cash register: who takes cash out (2.1), the close count sheet for big catalogs (4.10) and the close history (4.14). */
class PendingCashTest extends TestCase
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
        $this->cajero = User::factory()->create(['name' => 'Cajera Ana']);
        $this->admin = User::factory()->create();
    }

    protected function tearDown(): void
    {
        DB::purge('tenant');
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    private function business(string $type = 'cantina'): Business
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

    private function counts(Business $b, array $override = []): array
    {
        return collect($this->api($b, $this->owner, 'GET', 'products')->json())->filter(fn ($p) => $p['track_stock'] && $p['active'])
            ->map(fn ($p) => ['product_id' => $p['id'], 'counted' => $override[$p['id']] ?? $p['stock']])->values()->all();
    }

    public function test_cash_movements_store_who_registered_them(): void
    {
        $b = $this->business();
        $this->api($b, $this->cajero, 'POST', 'cash/open', ['opening_amount' => 100])->assertCreated();

        $session = $this->api($b, $this->cajero, 'POST', 'cash/movement', ['type' => 'out', 'amount' => 10, 'reason' => 'Compra de hielo'])->assertOk()->json('session');
        $this->assertSame($this->cajero->id, $session['movements'][0]['user_id']);
        $this->assertSame('Cajera Ana', $session['movements'][0]['user_name']);
        $this->assertSame(10.0, (float) $session['cash_out']);
    }

    public function test_a_worker_must_describe_an_outflow_and_an_admin_need_not(): void
    {
        $b = $this->business();
        $this->api($b, $this->cajero, 'POST', 'cash/open', ['opening_amount' => 100])->assertCreated();

        $this->api($b, $this->cajero, 'POST', 'cash/movement', ['type' => 'out', 'amount' => 10])->assertJsonValidationErrors('reason');
        $this->api($b, $this->cajero, 'POST', 'cash/movement', ['type' => 'out', 'amount' => 10, 'reason' => '  '])->assertJsonValidationErrors('reason');
        $this->api($b, $this->admin, 'POST', 'cash/movement', ['type' => 'out', 'amount' => 5])->assertOk();
    }

    public function test_the_owner_can_restrict_outflows_to_owner_and_admins(): void
    {
        $b = $this->business();
        $this->api($b, $this->cajero, 'POST', 'cash/open', ['opening_amount' => 100])->assertCreated();
        $this->api($b, $this->cajero, 'GET', 'cash/current')->assertJsonPath('settings.out_admin_only', false);

        $this->api($b, $this->cajero, 'PUT', 'cash/settings', ['out_admin_only' => true])->assertForbidden();
        $this->api($b, $this->admin, 'PUT', 'cash/settings', ['out_admin_only' => true])->assertOk()->assertJsonPath('out_admin_only', true);

        $this->api($b, $this->cajero, 'POST', 'cash/movement', ['type' => 'out', 'amount' => 10, 'reason' => 'Compra de hielo'])->assertForbidden();
        $this->api($b, $this->cajero, 'POST', 'cash/movement', ['type' => 'in', 'amount' => 10, 'reason' => 'Cambio'])->assertOk();
        $this->api($b, $this->owner, 'POST', 'cash/movement', ['type' => 'out', 'amount' => 10, 'reason' => 'Pago proveedor'])->assertOk();

        // the setting belongs to this business only
        $other = $this->business('bar');
        $this->api($other, $this->cajero, 'GET', 'cash/settings')->assertJsonPath('out_admin_only', false);
    }

    public function test_the_cash_shortage_lists_the_outflows_with_who_made_them(): void
    {
        $b = $this->business();
        $this->api($b, $this->cajero, 'POST', 'cash/open', ['opening_amount' => 100])->assertCreated();
        $this->api($b, $this->cajero, 'POST', 'cash/movement', ['type' => 'out', 'amount' => 30, 'reason' => 'Compra de hielo'])->assertOk();

        $res = $this->api($b, $this->cajero, 'POST', 'cash/close', ['closing_amount' => 50, 'counts' => $this->counts($b)])->assertOk();
        $this->assertSame('Cajera Ana', $res->json('outflows.0.user_name'));
        $debt = StaffDebt::withoutGlobalScopes()->findOrFail($res->json('debt.id'));
        $this->assertSame(20.0, $debt->amount);
        $this->assertSame($this->cajero->id, $debt->details['outflows'][0]['user_id']);
        $this->assertSame('Compra de hielo', $debt->details['outflows'][0]['reason']);
    }

    public function test_the_close_sheet_brings_categories_and_barcodes(): void
    {
        $b = $this->business();
        $this->api($b, $this->cajero, 'POST', 'cash/open', ['opening_amount' => 0])->assertCreated();
        $sheet = $this->api($b, $this->cajero, 'GET', 'cash/close-sheet')->assertOk()->json();

        $this->assertNotEmpty($sheet['products']);
        $this->assertArrayHasKey('category_id', $sheet['products'][0]);
        $this->assertArrayHasKey('barcode', $sheet['products'][0]);
        $ids = collect($sheet['categories'])->pluck('id');
        collect($sheet['products'])->pluck('category_id')->filter()->each(fn ($id) => $this->assertTrue($ids->contains($id)));
    }

    public function test_a_close_keeps_its_reconciliation_and_only_admins_see_the_history(): void
    {
        $b = $this->business();
        $p = collect($this->api($b, $this->owner, 'GET', 'products')->json())->first(fn ($p) => $p['track_stock'] && ! $p['is_ingredient'] && $p['stock'] >= 2);
        $this->api($b, $this->cajero, 'POST', 'cash/open', ['opening_amount' => 100])->assertCreated();
        $this->api($b, $this->cajero, 'POST', 'cash/movement', ['type' => 'out', 'amount' => 10, 'reason' => 'Compra de hielo'])->assertOk();
        $this->api($b, $this->cajero, 'POST', 'cash/close', [
            'closing_amount' => 80, 'counts' => $this->counts($b, [$p['id'] => $p['stock'] - 1]),
        ])->assertOk();

        $this->api($b, $this->cajero, 'GET', 'cash/closes')->assertForbidden();
        $this->api($b, $this->cajero, 'GET', 'cash/history')->assertForbidden();

        $list = $this->api($b, $this->admin, 'GET', 'cash/closes')->assertOk()->json();
        $this->assertCount(1, $list);
        $row = $list[0];
        $this->assertSame('Cajera Ana', $row['opened_by_name']);
        $this->assertSame('Cajera Ana', $row['closed_by_name']);
        $this->assertEqualsWithDelta(90, $row['expected_cash'], 0.001);
        $this->assertEqualsWithDelta(80, $row['closing_amount'], 0.001);
        $this->assertEqualsWithDelta(-10, $row['difference'], 0.001);
        $this->assertSame(1, $row['stock_shortages']);
        $this->assertSame(2, $row['debts_count']); // cash + stock shortage
        $this->assertTrue($row['has_report']);

        $detail = $this->api($b, $this->owner, 'GET', "cash/closes/{$row['id']}")->assertOk()->json();
        $report = $detail['report'];
        $this->assertEqualsWithDelta(-10, $report['cash']['difference'], 0.001);
        $this->assertSame('Cajera Ana', $report['outflows'][0]['user_name']);
        $line = collect($report['reconciliation'])->firstWhere('product_id', $p['id']);
        $this->assertEqualsWithDelta(-1, $line['difference'], 0.001);
        $this->assertNotNull($line['debt_id']);
        $this->assertEqualsCanonicalizing(['cash_shortage', 'stock_shortage'], collect($report['debts'])->pluck('kind')->all());
        $this->assertSame(3, $report['return_days']);
    }

    public function test_an_old_close_without_snapshot_still_shows_its_detail(): void
    {
        $b = $this->business();
        $this->api($b, $this->cajero, 'POST', 'cash/open', ['opening_amount' => 100])->assertCreated();
        $id = $this->api($b, $this->cajero, 'POST', 'cash/close', ['closing_amount' => 100, 'counts' => $this->counts($b)])->assertOk()->json('session.id');
        CashSession::withoutGlobalScopes()->whereKey($id)->update(['close_report' => null, 'has_close_report' => false]); // as a close from before core/0012

        $this->api($b, $this->admin, 'GET', 'cash/closes')->assertOk()->assertJsonPath('0.has_report', false);
        $this->api($b, $this->admin, 'GET', "cash/closes/{$id}")->assertOk()
            ->assertJsonPath('report.legacy', true)->assertJsonPath('report.cash.difference', 0);
    }

    public function test_the_close_history_does_not_leak_between_businesses(): void
    {
        $a = $this->business();
        $this->api($a, $this->owner, 'POST', 'cash/open', ['opening_amount' => 0])->assertCreated();
        $id = $this->api($a, $this->owner, 'POST', 'cash/close', ['closing_amount' => 0, 'counts' => $this->counts($a)])->assertOk()->json('session.id');

        $other = $this->business('bar');
        $this->assertCount(0, $this->api($other, $this->owner, 'GET', 'cash/closes')->json());
        $this->api($other, $this->owner, 'GET', "cash/closes/{$id}")->assertNotFound();
    }

    public function test_a_movement_made_outside_the_cash_screen_also_records_who_made_it(): void
    {
        $b = $this->business('cantina');
        $customer = $this->api($b, $this->owner, 'POST', 'customers', ['name' => 'Cliente Fondo'])->assertCreated()->json();
        $this->api($b, $this->cajero, 'POST', 'cash/open', ['opening_amount' => 0])->assertCreated();
        $this->api($b, $this->admin, 'POST', "customers/{$customer['id']}/fund", ['type' => 'deposit', 'amount' => 50, 'method' => 'cash'])->assertOk();

        $movement = $this->api($b, $this->cajero, 'GET', 'cash/current')->json('session.movements.0');
        $this->assertSame($this->admin->id, $movement['user_id']);
    }

    public function test_a_big_catalog_count_is_not_cut_by_the_request_limit(): void
    {
        $b = $this->business();
        $this->api($b, $this->cajero, 'POST', 'cash/open', ['opening_amount' => 0])->assertCreated();
        // more rows than the old 2000 limit (ids that are not tracked products are ignored)
        $filler = collect(range(1, 2100))->map(fn ($i) => ['product_id' => 900000 + $i, 'counted' => 0])->all();

        $this->api($b, $this->cajero, 'POST', 'cash/close', ['closing_amount' => 0, 'counts' => [...$this->counts($b), ...$filler]])->assertOk();
    }
}
