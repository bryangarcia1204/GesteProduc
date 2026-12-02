<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\Tenant\Customer;
use App\Models\Tenant\StaffDebt;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Phase 4: orders module for POS/cantina, customer credit on marcha, reservations holding tables, shift close. */
class Phase4Test extends TestCase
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

    private function shelf(Business $b): array
    {
        return collect($this->api($b, $this->owner, 'GET', 'products')->json())->first(fn ($p) => $p['track_stock'] && ! $p['send_to_kitchen'] && ! $p['is_ingredient']);
    }

    private function stock(Business $b, int $id): float
    {
        return (float) collect($this->api($b, $this->owner, 'GET', 'products')->json())->firstWhere('id', $id)['stock'];
    }

    private function counts(Business $b, array $override = []): array
    {
        return collect($this->api($b, $this->owner, 'GET', 'products')->json())->filter(fn ($p) => $p['track_stock'] && $p['active'])
            ->map(fn ($p) => ['product_id' => $p['id'], 'counted' => $override[$p['id']] ?? $p['stock']])->values()->all();
    }

    private function customer(Business $b, float $limit): array
    {
        return $this->api($b, $this->cajero, 'POST', 'customers', ['name' => 'Doña Rosa', 'credit_limit' => $limit])->assertCreated()->json();
    }

    // ------------------------------------------------------------------ 4.1

    public function test_cantina_and_punto_venta_get_the_orders_screen(): void
    {
        foreach (['cantina', 'punto_venta'] as $type) {
            $b = $this->business($type);
            $this->assertContains('orders', $b->modules);
        }
    }

    public function test_the_migration_adds_the_orders_module_to_existing_pos_businesses(): void
    {
        $b = $this->business('cantina');
        $b->update(['modules' => array_values(array_diff($b->modules, ['orders']))]);
        $this->assertNotContains('orders', $b->fresh()->modules);

        $migration = require database_path('migrations/2026_12_04_100000_add_orders_module_to_pos_businesses.php');
        $migration->up();
        $this->assertContains('orders', $b->fresh()->modules);
    }

    // ------------------------------------------------------------------ 4.3

    public function test_marcha_turns_a_customers_order_into_their_debt_within_the_limit(): void
    {
        $b = $this->business('cantina');
        $p = $this->shelf($b);
        $c = $this->customer($b, $p['price'] * 3);

        $order = $this->api($b, $this->cajero, 'POST', 'orders', ['type' => 'delivery', 'customer_id' => $c['id'],
            'items' => [['product_id' => $p['id'], 'quantity' => 2]], 'fire' => true])->assertCreated()->json();
        $this->assertTrue($order['on_credit']);
        $this->assertEqualsWithDelta($p['price'] * 2, Customer::withoutGlobalScopes()->find($c['id'])->balance, 0.001);

        // visible in the customer's detail, with the products and values
        $detail = $this->api($b, $this->cajero, 'GET', 'customers/'.$c['id'])->assertOk()->json();
        $this->assertCount(1, $detail['open_orders']);
        $this->assertSame($p['name'], $detail['open_orders'][0]['items'][0]['name']);
        $this->assertEqualsWithDelta($p['price'] * 2, $detail['open_orders'][0]['credit_amount'], 0.001);

        // the credit limit holds: one more unit fits, two more do not
        $over = $this->api($b, $this->cajero, 'POST', 'orders', ['type' => 'delivery', 'customer_id' => $c['id'],
            'items' => [['product_id' => $p['id'], 'quantity' => 2]], 'fire' => true]);
        $over->assertUnprocessable();
        $this->assertEqualsWithDelta($p['price'] * 2, Customer::withoutGlobalScopes()->find($c['id'])->balance, 0.001, 'a refused marcha leaves no trace');
        $this->assertSame(48.0, $this->stock($b, $p['id']), 'nor does it take stock out');
    }

    public function test_paying_a_credit_order_settles_the_customers_debt_without_counting_it_twice(): void
    {
        $b = $this->business('cantina');
        $p = $this->shelf($b);
        $c = $this->customer($b, 1000);
        $this->api($b, $this->cajero, 'POST', 'cash/open', ['opening_amount' => 0])->assertCreated();

        $a = $this->api($b, $this->cajero, 'POST', 'orders', ['type' => 'delivery', 'customer_id' => $c['id'], 'items' => [['product_id' => $p['id'], 'quantity' => 2]], 'fire' => true])->json();
        $this->api($b, $this->cajero, 'POST', "orders/{$a['id']}/pay", ['payment_method' => 'cash', 'amount_received' => 999])->assertOk()->assertJsonPath('on_credit', false);
        $this->assertEqualsWithDelta(0, Customer::withoutGlobalScopes()->find($c['id'])->balance, 0.001);

        // paid "a crédito": it stays as the customer's regular debt, once
        $o = $this->api($b, $this->cajero, 'POST', 'orders', ['type' => 'delivery', 'customer_id' => $c['id'], 'items' => [['product_id' => $p['id'], 'quantity' => 1]], 'fire' => true])->json();
        $this->api($b, $this->cajero, 'POST', "orders/{$o['id']}/pay", ['payment_method' => 'credit'])->assertOk();
        $this->assertEqualsWithDelta($p['price'], Customer::withoutGlobalScopes()->find($c['id'])->balance, 0.001);
    }

    public function test_cancelling_a_credit_order_clears_the_customer_and_charges_the_worker(): void
    {
        $b = $this->business('cantina');
        $p = $this->shelf($b);
        $c = $this->customer($b, 1000);
        $o = $this->api($b, $this->cajero, 'POST', 'orders', ['type' => 'delivery', 'customer_id' => $c['id'], 'items' => [['product_id' => $p['id'], 'quantity' => 1]], 'fire' => true])->json();

        $res = $this->api($b, $this->cajero, 'POST', "orders/{$o['id']}/cancel", ['reason' => 'No era para él'])->assertOk();
        $this->assertSame(1, $res->json('summary.charged'));
        $this->assertNotNull($res->json('debt'));
        $this->assertEqualsWithDelta(0, Customer::withoutGlobalScopes()->find($c['id'])->balance, 0.001);
    }

    public function test_a_customers_new_limit_cannot_be_below_what_they_owe(): void
    {
        $b = $this->business('cantina');
        $p = $this->shelf($b);
        $c = $this->customer($b, 1000);
        $this->api($b, $this->cajero, 'POST', 'orders', ['type' => 'delivery', 'customer_id' => $c['id'], 'items' => [['product_id' => $p['id'], 'quantity' => 2]], 'fire' => true])->assertCreated();
        $this->api($b, $this->admin, 'PUT', 'customers/'.$c['id'], ['name' => 'Doña Rosa', 'credit_limit' => 1])->assertUnprocessable();
    }

    // ------------------------------------------------------------------ 4.4

    public function test_a_reservation_holds_its_table(): void
    {
        $b = $this->business('restaurante');
        $table = $this->api($b, $this->cajero, 'GET', 'tables')->json()[0];
        $res = $this->api($b, $this->cajero, 'POST', 'reservations', ['customer_name' => 'Familia Pérez', 'people' => 4, 'table_id' => $table['id'],
            'reserved_at' => now()->addMinutes(30)->toDateTimeString(), 'status' => 'confirmed'])->assertCreated()->json();

        // the table shows as reserved and nobody else can open it
        $t = collect($this->api($b, $this->cajero, 'GET', 'tables')->json())->firstWhere('id', $table['id']);
        $this->assertSame('reserved', $t['status']);
        $this->assertSame('Familia Pérez', $t['reservation']['customer_name']);
        $this->api($b, $this->cajero, 'POST', 'orders', ['type' => 'table', 'table_id' => $table['id'], 'items' => []])->assertUnprocessable();

        // only an owner/admin can force it
        $this->api($b, $this->admin, 'POST', 'orders', ['type' => 'table', 'table_id' => $table['id'], 'items' => [], 'force_reservation' => true])->assertCreated();
    }

    public function test_seating_a_reservation_opens_the_table_and_paying_completes_it(): void
    {
        $b = $this->business('restaurante');
        $table = $this->api($b, $this->cajero, 'GET', 'tables')->json()[0];
        $p = $this->shelf($b);
        $res = $this->api($b, $this->cajero, 'POST', 'reservations', ['customer_name' => 'Familia Pérez', 'table_id' => $table['id'],
            'reserved_at' => now()->addMinutes(20)->toDateTimeString(), 'status' => 'pending'])->json();

        $order = $this->api($b, $this->cajero, 'POST', 'orders', ['type' => 'table', 'table_id' => $table['id'], 'reservation_id' => $res['id'],
            'items' => [['product_id' => $p['id'], 'quantity' => 1]]])->assertCreated()->json();
        $this->assertSame($res['id'], $order['reservation_id']);
        $this->assertSame('seated', collect($this->api($b, $this->cajero, 'GET', 'reservations')->json())->firstWhere('id', $res['id'])['status']);
        $this->assertSame('occupied', collect($this->api($b, $this->cajero, 'GET', 'tables')->json())->firstWhere('id', $table['id'])['status']);

        $this->api($b, $this->cajero, 'POST', 'cash/open', ['opening_amount' => 0])->assertCreated();
        $this->api($b, $this->cajero, 'POST', "orders/{$order['id']}/pay", ['payment_method' => 'cash', 'amount_received' => 999])->assertOk();
        $this->assertSame('completed', collect($this->api($b, $this->cajero, 'GET', 'reservations')->json())->firstWhere('id', $res['id'])['status']);
        $this->assertSame('free', collect($this->api($b, $this->cajero, 'GET', 'tables')->json())->firstWhere('id', $table['id'])['status']);

        // a reservation already seated cannot be seated again
        $this->api($b, $this->cajero, 'POST', 'orders', ['type' => 'table', 'table_id' => $table['id'], 'reservation_id' => $res['id'], 'items' => []])->assertUnprocessable();
    }

    public function test_two_reservations_cannot_overlap_on_a_table_and_far_ones_do_not_hold_it(): void
    {
        $b = $this->business('restaurante');
        $table = $this->api($b, $this->cajero, 'GET', 'tables')->json()[0];
        $at = now()->addDays(2)->setTime(20, 0);
        $this->api($b, $this->cajero, 'POST', 'reservations', ['customer_name' => 'A', 'table_id' => $table['id'], 'reserved_at' => $at->toDateTimeString()])->assertCreated();

        $this->api($b, $this->cajero, 'POST', 'reservations', ['customer_name' => 'B', 'table_id' => $table['id'], 'reserved_at' => $at->copy()->addMinutes(60)->toDateTimeString()])->assertUnprocessable();
        $this->api($b, $this->cajero, 'POST', 'reservations', ['customer_name' => 'C', 'table_id' => $table['id'], 'reserved_at' => $at->copy()->addMinutes(120)->toDateTimeString()])->assertCreated();

        // a reservation for the day after tomorrow does not hold the table today
        $this->api($b, $this->cajero, 'POST', 'orders', ['type' => 'table', 'table_id' => $table['id'], 'items' => []])->assertCreated();
    }

    // ------------------------------------------------------------------ 4.2

    public function test_closing_requires_a_blind_count_of_every_tracked_product(): void
    {
        $b = $this->business('cantina');
        $this->api($b, $this->cajero, 'POST', 'cash/open', ['opening_amount' => 100])->assertCreated();

        $sheet = $this->api($b, $this->cajero, 'GET', 'cash/close-sheet')->assertOk()->json();
        $this->assertNotEmpty($sheet['products']);
        $this->assertArrayNotHasKey('stock', $sheet['products'][0], 'the count is blind');
        $this->assertSame(3, $sheet['default_return_days']);

        $this->api($b, $this->cajero, 'POST', 'cash/close', ['closing_amount' => 100])->assertUnprocessable();
        $this->api($b, $this->cajero, 'POST', 'cash/close', ['closing_amount' => 100, 'skip_count' => true])->assertForbidden();
        $this->api($b, $this->cajero, 'POST', 'cash/close', ['closing_amount' => 100, 'counts' => $this->counts($b)])->assertOk();
    }

    public function test_an_unjustified_shortage_becomes_a_debt_with_a_return_deadline_and_the_stock_is_realigned(): void
    {
        $b = $this->business('cantina');
        $p = $this->shelf($b);
        $this->api($b, $this->cajero, 'POST', 'cash/open', ['opening_amount' => 0])->assertCreated();

        // a sale explains 2 units; 3 more are missing
        $this->api($b, $this->cajero, 'POST', 'cash/open', ['opening_amount' => 0]); // (already open: ignored)
        $this->api($b, $this->cajero, 'POST', 'orders', ['type' => 'counter', 'items' => [['product_id' => $p['id'], 'quantity' => 2]],
            'pay' => ['payment_method' => 'cash', 'amount_received' => 999]])->assertCreated();

        $res = $this->api($b, $this->admin, 'POST', 'cash/close', ['closing_amount' => $p['price'] * 2, 'return_days' => 5,
            'responsible_user_id' => $this->cajero->id, 'counts' => $this->counts($b, [$p['id'] => 45])])->assertOk();

        $rec = collect($res->json('reconciliation'))->firstWhere('product_id', $p['id']);
        $this->assertSame(50.0, (float) $rec['opening']);
        $this->assertSame(-2.0, (float) $rec['movements']['sale']);
        $this->assertSame(48.0, (float) $rec['expected']);
        $this->assertSame(45.0, (float) $rec['counted']);
        $this->assertSame(-3.0, (float) $rec['difference']);

        $debt = StaffDebt::withoutGlobalScopes()->where('product_id', $p['id'])->firstOrFail();
        $this->assertSame($this->cajero->id, $debt->user_id);
        $this->assertSame('stock_shortage', $debt->kind);
        $this->assertEqualsWithDelta($p['price'] * 3, $debt->amount, 0.001);
        $this->assertEqualsWithDelta(5, now()->diffInDays($debt->due_at, true), 0.1);
        $this->assertSame(45.0, $this->stock($b, $p['id']), 'the system is realigned with the shelf');
    }

    public function test_a_surplus_only_adjusts_and_a_worker_cannot_choose_the_deadline(): void
    {
        $b = $this->business('cantina');
        $p = $this->shelf($b);
        $this->api($b, $this->cajero, 'POST', 'cash/open', ['opening_amount' => 0])->assertCreated();
        $res = $this->api($b, $this->cajero, 'POST', 'cash/close', ['closing_amount' => 0, 'return_days' => 30, 'counts' => $this->counts($b, [$p['id'] => 60])])->assertOk();
        $this->assertSame(10.0, (float) collect($res->json('reconciliation'))->firstWhere('product_id', $p['id'])['difference']);
        $this->assertSame(0, StaffDebt::withoutGlobalScopes()->count());
        $this->assertSame(60.0, $this->stock($b, $p['id']));
    }

    public function test_a_marchada_unpaid_order_is_a_loss_at_close_and_needs_the_forced_close(): void
    {
        $b = $this->business('cantina');
        $p = $this->shelf($b);
        $this->api($b, $this->cajero, 'POST', 'cash/open', ['opening_amount' => 0])->assertCreated();
        $o = $this->api($b, $this->cajero, 'POST', 'orders', ['type' => 'counter', 'items' => [['product_id' => $p['id'], 'quantity' => 2]], 'fire' => true])->assertCreated()->json();

        $sheet = $this->api($b, $this->cajero, 'GET', 'cash/close-sheet')->json();
        $this->assertSame('marchada', $sheet['orders'][0]['kind']);

        $this->api($b, $this->cajero, 'POST', 'cash/close', ['closing_amount' => 0, 'counts' => $this->counts($b)])->assertUnprocessable();
        $res = $this->api($b, $this->cajero, 'POST', 'cash/close', ['closing_amount' => 0, 'force' => true, 'counts' => $this->counts($b)])->assertOk();
        $this->assertSame(1, $res->json('orders.charged'));
        $debt = StaffDebt::withoutGlobalScopes()->where('order_id', $o['id'])->firstOrFail();
        $this->assertSame('cancelled_order', $debt->kind);
        $this->assertSame($this->cajero->id, $debt->user_id);
        $this->assertEqualsWithDelta($p['price'] * 2, $debt->amount, 0.001);
        $this->assertSame('cancelled', $this->api($b, $this->cajero, 'GET', "orders/{$o['id']}")->json('status'));
    }

    public function test_an_order_left_without_marchar_needs_an_explanation_and_the_admin_decides(): void
    {
        $b = $this->business('cantina');
        $p = $this->shelf($b);
        $this->api($b, $this->cajero, 'POST', 'cash/open', ['opening_amount' => 0])->assertCreated();
        $o = $this->api($b, $this->cajero, 'POST', 'orders', ['type' => 'counter', 'items' => [['product_id' => $p['id'], 'quantity' => 2]]])->assertCreated()->json();
        $body = ['closing_amount' => 0, 'force' => true, 'counts' => $this->counts($b)];

        // no explanation, no close
        $this->api($b, $this->cajero, 'POST', 'cash/close', $body)->assertUnprocessable();
        $this->api($b, $this->cajero, 'POST', 'cash/close', $body + ['explanations' => [$o['id'] => '  ']])->assertUnprocessable();
        $res = $this->api($b, $this->cajero, 'POST', 'cash/close', $body + ['explanations' => [$o['id'] => 'El cliente nunca volvió']])->assertOk();
        $this->assertSame(1, $res->json('orders.unfired'));
        $this->assertSame(0, StaffDebt::withoutGlobalScopes()->count(), 'nothing is charged until an admin decides');

        // the worker sees it, cannot decide; the admin applies the debt (or dismisses)
        $findings = $this->api($b, $this->cajero, 'GET', 'shift-findings')->assertOk()->json();
        $this->assertCount(1, $findings);
        $this->assertSame('El cliente nunca volvió', $findings[0]['explanation']);
        $this->api($b, $this->cajero, 'POST', "shift-findings/{$findings[0]['id']}/decide", ['apply' => true])->assertForbidden();

        $done = $this->api($b, $this->admin, 'POST', "shift-findings/{$findings[0]['id']}/decide", ['apply' => true, 'note' => 'Debía avisar'])->assertOk()->json();
        $this->assertSame('debt_applied', $done['status']);
        $this->assertSame('unfired_order', $done['debt']['kind']);
        $this->assertEqualsWithDelta($p['price'] * 2, $done['debt']['amount'], 0.001);
        $this->assertSame($this->cajero->id, $done['debt']['user_id']);
        $this->api($b, $this->admin, 'POST', "shift-findings/{$findings[0]['id']}/decide", ['apply' => false])->assertUnprocessable(); // already decided

        // this kind of debt is only settled with money (no product to give back)
        $this->api($b, $this->cajero, 'POST', "debts/{$done['debt']['id']}/report-recovery", ['note' => 'x'])->assertUnprocessable();
        $this->assertSame(48.0 + 2.0, $this->stock($b, $p['id']), 'nothing left the shelf');
    }

    public function test_dismissing_a_case_charges_nobody_and_only_admins_may_carry_orders_over(): void
    {
        $b = $this->business('cantina');
        $p = $this->shelf($b);
        $c = $this->customer($b, 1000);
        $this->api($b, $this->cajero, 'POST', 'cash/open', ['opening_amount' => 0])->assertCreated();
        $unfired = $this->api($b, $this->cajero, 'POST', 'orders', ['type' => 'counter', 'items' => [['product_id' => $p['id'], 'quantity' => 1]]])->json();
        $credit = $this->api($b, $this->cajero, 'POST', 'orders', ['type' => 'delivery', 'customer_id' => $c['id'], 'items' => [['product_id' => $p['id'], 'quantity' => 1]], 'fire' => true])->json();
        $tab = $this->api($b, $this->cajero, 'POST', 'orders', ['type' => 'counter', 'items' => [['product_id' => $p['id'], 'quantity' => 1]], 'fire' => true])->json();
        $body = ['closing_amount' => 0, 'force' => true, 'counts' => $this->counts($b), 'explanations' => [$unfired['id'] => 'Se me olvidó']];

        // a worker cannot carry orders over
        $this->api($b, $this->cajero, 'POST', 'cash/close', $body + ['carry_orders' => [$tab['id']]])->assertForbidden();

        // an admin carries the marchada order; the customer's credit order stays open by itself
        $res = $this->api($b, $this->admin, 'POST', 'cash/close', $body + ['carry_orders' => [$tab['id']]])->assertOk();
        $this->assertSame(['carried' => 2, 'charged' => 0, 'unfired' => 1], $res->json('orders'));
        $this->assertSame('open', $this->api($b, $this->admin, 'GET', "orders/{$tab['id']}")->json('status'));
        $this->assertSame('open', $this->api($b, $this->admin, 'GET', "orders/{$credit['id']}")->json('status'));
        $this->assertEqualsWithDelta($p['price'], Customer::withoutGlobalScopes()->find($c['id'])->balance, 0.001, 'still the customer\'s debt');

        $f = $this->api($b, $this->admin, 'GET', 'shift-findings')->json()[0];
        $this->api($b, $this->owner, 'POST', "shift-findings/{$f['id']}/decide", ['apply' => false, 'note' => 'Justificado'])->assertOk()->assertJsonPath('status', 'dismissed');
        $this->assertSame(0, StaffDebt::withoutGlobalScopes()->count());
        $this->assertCount(0, $this->api($b, $this->admin, 'GET', 'shift-findings')->json());
    }

    public function test_findings_and_close_sheets_do_not_leak_between_businesses(): void
    {
        $a = $this->business('cantina');
        Sanctum::actingAs($this->owner);
        $slug = $this->postJson('/api/businesses', ['name' => 'Otra Cantina', 'type' => 'cantina', 'demo_data' => true])->assertCreated()->json('slug');
        $other = Business::where('slug', $slug)->firstOrFail();

        $p = $this->shelf($a);
        $this->api($a, $this->owner, 'POST', 'cash/open', ['opening_amount' => 0])->assertCreated();
        $o = $this->api($a, $this->owner, 'POST', 'orders', ['type' => 'counter', 'items' => [['product_id' => $p['id'], 'quantity' => 1]]])->json();
        $this->api($a, $this->owner, 'POST', 'cash/close', ['closing_amount' => 0, 'force' => true, 'counts' => $this->counts($a), 'explanations' => [$o['id'] => 'x']])->assertOk();

        $this->assertCount(1, $this->api($a, $this->owner, 'GET', 'shift-findings')->json());
        $this->assertCount(0, $this->api($other, $this->owner, 'GET', 'shift-findings')->json());
        $this->api($other, $this->owner, 'POST', 'cash/open', ['opening_amount' => 0])->assertCreated();
        $this->assertCount(0, $this->api($other, $this->owner, 'GET', 'cash/close-sheet')->json('orders'));
    }

    // ------------------------------------------------------------------ fondo (saldo a favor) and limit 0

    public function test_a_customer_without_a_limit_has_no_credit(): void
    {
        $b = $this->business('cantina');
        $p = $this->shelf($b);
        $c = $this->customer($b, 0);

        $res = $this->api($b, $this->cajero, 'POST', 'orders', ['type' => 'delivery', 'customer_id' => $c['id'], 'items' => [['product_id' => $p['id'], 'quantity' => 1]], 'fire' => true]);
        $res->assertUnprocessable();
        $this->assertStringContainsString('no tiene crédito', $res->json('message'));
        $this->assertSame(50.0, $this->stock($b, $p['id']), 'nothing left the shelf');
    }

    public function test_only_an_admin_assigns_the_fund_and_the_money_goes_through_the_register(): void
    {
        $b = $this->business('cantina');
        $c = $this->customer($b, 0);

        $this->api($b, $this->cajero, 'POST', "customers/{$c['id']}/fund", ['type' => 'deposit', 'amount' => 50, 'method' => 'cash'])->assertForbidden();
        $this->api($b, $this->admin, 'POST', "customers/{$c['id']}/fund", ['type' => 'deposit', 'amount' => 50, 'method' => 'cash'])->assertUnprocessable(); // register closed
        $this->api($b, $this->admin, 'POST', "customers/{$c['id']}/fund", ['type' => 'deposit', 'amount' => 50, 'method' => 'transfer'])->assertUnprocessable(); // reference needed

        $this->api($b, $this->cajero, 'POST', 'cash/open', ['opening_amount' => 0])->assertCreated();
        $this->api($b, $this->admin, 'POST', "customers/{$c['id']}/fund", ['type' => 'deposit', 'amount' => 50, 'method' => 'cash'])->assertOk()->assertJsonPath('fund', 50);
        $this->assertSame(50.0, (float) $this->api($b, $this->cajero, 'GET', 'cash/current')->json('session.cash_in'));

        $this->api($b, $this->admin, 'POST', "customers/{$c['id']}/fund", ['type' => 'withdraw', 'amount' => 80, 'method' => 'cash'])->assertUnprocessable();
        $this->api($b, $this->admin, 'POST', "customers/{$c['id']}/fund", ['type' => 'withdraw', 'amount' => 20, 'method' => 'cash'])->assertOk()->assertJsonPath('fund', 30);
        $detail = $this->api($b, $this->cajero, 'GET', "customers/{$c['id']}")->json();
        $this->assertCount(2, $detail['fund_movements']);
        $this->api($b, $this->admin, 'DELETE', "customers/{$c['id']}")->assertUnprocessable(); // still has fund
    }

    public function test_the_fund_pays_first_and_the_rest_is_debt_within_the_limit(): void
    {
        $b = $this->business('cantina');
        $p = $this->shelf($b);
        $price = (float) $p['price'];
        $c = $this->customer($b, $price * 2);              // limit: two units of debt
        $this->api($b, $this->cajero, 'POST', 'cash/open', ['opening_amount' => 0])->assertCreated();
        $this->api($b, $this->admin, 'POST', "customers/{$c['id']}/fund", ['type' => 'deposit', 'amount' => $price * 1.5, 'method' => 'transfer', 'notes' => 'Op 1'])->assertOk();

        // 3 units: 1.5 from the fund, 1.5 debt (fits the limit of 2)
        $o = $this->api($b, $this->cajero, 'POST', 'orders', ['type' => 'delivery', 'customer_id' => $c['id'], 'items' => [['product_id' => $p['id'], 'quantity' => 3]], 'fire' => true])->assertCreated()->json();
        $this->assertEqualsWithDelta($price * 1.5, $o['fund_used'], 0.001);
        $this->assertEqualsWithDelta($price * 1.5, $o['credit_amount'], 0.001);
        $cust = Customer::withoutGlobalScopes()->find($c['id']);
        $this->assertEqualsWithDelta(0, $cust->fund, 0.001);
        $this->assertEqualsWithDelta($price * 1.5, $cust->balance, 0.001);

        // paying in cash only charges what the fund did not cover; the debt is cleared
        $paid = $this->api($b, $this->cajero, 'POST', "orders/{$o['id']}/pay", ['payment_method' => 'cash', 'amount_received' => $price * 1.5])->assertOk();
        $this->assertSame(false, $paid->json('on_credit'));
        $this->assertEqualsWithDelta(0, Customer::withoutGlobalScopes()->find($c['id'])->balance, 0.001);
        $session = $this->api($b, $this->cajero, 'GET', 'cash/current')->json('session');
        $this->assertEqualsWithDelta($price * 1.5, $session['sales_by_method']['cash']['total'], 0.001, 'the fund part never goes through the register');

        // with no fund left, the limit applies to the whole order
        $this->api($b, $this->cajero, 'POST', 'orders', ['type' => 'delivery', 'customer_id' => $c['id'], 'items' => [['product_id' => $p['id'], 'quantity' => 3]], 'fire' => true])->assertUnprocessable();
    }

    public function test_paying_with_the_fund_needs_enough_balance_and_a_cancel_gives_it_back(): void
    {
        $b = $this->business('cantina');
        $p = $this->shelf($b);
        $price = (float) $p['price'];
        $c = $this->customer($b, 0);
        $this->api($b, $this->cajero, 'POST', 'cash/open', ['opening_amount' => 0])->assertCreated();
        $this->api($b, $this->admin, 'POST', "customers/{$c['id']}/fund", ['type' => 'deposit', 'amount' => $price, 'method' => 'cash'])->assertOk();

        $big = $this->api($b, $this->cajero, 'POST', 'orders', ['type' => 'counter', 'customer_id' => $c['id'], 'items' => [['product_id' => $p['id'], 'quantity' => 2]]])->json();
        $this->api($b, $this->cajero, 'POST', "orders/{$big['id']}/pay", ['payment_method' => 'fund'])->assertUnprocessable();
        $this->assertEqualsWithDelta($price, Customer::withoutGlobalScopes()->find($c['id'])->fund, 0.001, 'a refused payment leaves the fund untouched');

        $one = $this->api($b, $this->cajero, 'POST', 'orders', ['type' => 'counter', 'customer_id' => $c['id'], 'items' => [['product_id' => $p['id'], 'quantity' => 1]]])->json();
        $this->api($b, $this->cajero, 'POST', "orders/{$one['id']}/pay", ['payment_method' => 'fund'])->assertOk()->assertJsonPath('payment_method', 'fund');
        $this->assertEqualsWithDelta(0, Customer::withoutGlobalScopes()->find($c['id'])->fund, 0.001);

        // an order marchada against the fund and then cancelled returns the fund (the worker answers for the loss)
        $this->api($b, $this->admin, 'POST', "customers/{$c['id']}/fund", ['type' => 'deposit', 'amount' => $price, 'method' => 'cash'])->assertOk();
        $m = $this->api($b, $this->cajero, 'POST', 'orders', ['type' => 'delivery', 'customer_id' => $c['id'], 'items' => [['product_id' => $p['id'], 'quantity' => 1]], 'fire' => true])->json();
        $this->assertEqualsWithDelta(0, Customer::withoutGlobalScopes()->find($c['id'])->fund, 0.001);
        $this->api($b, $this->cajero, 'POST', "orders/{$m['id']}/cancel", ['reason' => 'Error'])->assertOk();
        $this->assertEqualsWithDelta($price, Customer::withoutGlobalScopes()->find($c['id'])->fund, 0.001);
    }

    public function test_overdue_return_deadlines_raise_a_notice_for_the_owner(): void
    {
        $b = $this->business('cantina');
        $p = $this->shelf($b);
        $this->api($b, $this->cajero, 'POST', 'cash/open', ['opening_amount' => 0])->assertCreated();
        $this->api($b, $this->cajero, 'POST', 'cash/close', ['closing_amount' => 0, 'counts' => $this->counts($b, [$p['id'] => 40])])->assertOk();

        Sanctum::actingAs($this->owner);
        $notices = fn () => collect($this->getJson('/api/overview')->json())->firstWhere('slug', $b->slug)['notices'];

        $this->assertFalse(collect($notices())->contains(fn ($n) => str_contains($n['text'], 'vencido')), 'not overdue yet');
        StaffDebt::withoutGlobalScopes()->update(['due_at' => now()->subDay()]);
        $this->assertTrue(collect($notices())->contains(fn ($n) => str_contains($n['text'], 'vencido') && $n['level'] === 'danger'));
    }
}
