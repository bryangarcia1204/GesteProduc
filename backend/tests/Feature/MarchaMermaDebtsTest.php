<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\Tenant\Product;
use App\Models\Tenant\StaffDebt;
use App\Models\User;
use App\Services\TenantManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Phase 2: marcha (inventory out when sent), merma, and worker debts. */
class MarchaMermaDebtsTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    private User $owner;

    private User $cajero;

    private User $admin;

    private Business $biz;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/gp-tests-'.uniqid();
        File::ensureDirectoryExists($this->dir);
        config(['tenancy.sqlite_path' => $this->dir, 'tenancy.driver' => 'sqlite']);

        $this->owner = User::factory()->create();
        Sanctum::actingAs($this->owner);
        $slug = $this->postJson('/api/businesses', ['name' => 'Restaurante Uno', 'type' => 'restaurante', 'demo_data' => true])->assertCreated()->json('slug');
        $this->biz = Business::where('slug', $slug)->firstOrFail();

        $this->cajero = User::factory()->create();
        $this->admin = User::factory()->create();
        $this->biz->users()->attach($this->cajero->id, ['role' => 'cajero']);
        $this->biz->users()->attach($this->admin->id, ['role' => 'admin']);
    }

    protected function tearDown(): void
    {
        DB::purge('tenant');
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    private function api(User $u, string $method, string $path, array $body = [])
    {
        Sanctum::actingAs($u);

        return $this->json($method, "/api/b/{$this->biz->slug}/".$path, $body);
    }

    /** A product that is NOT prepared in the kitchen and tracks stock (stock 50, price from the seed). */
    private function shelfProduct(): array
    {
        return collect($this->api($this->owner, 'GET', 'products')->json())->first(fn ($p) => $p['track_stock'] && ! $p['send_to_kitchen']);
    }

    private function kitchenProduct(): array
    {
        return collect($this->api($this->owner, 'GET', 'products')->json())->first(fn ($p) => $p['send_to_kitchen']);
    }

    private function stock(int $productId): float
    {
        return (float) collect($this->api($this->owner, 'GET', 'products')->json())->firstWhere('id', $productId)['stock'];
    }

    /** The blind count of the close: what is really on the shelf (here: what the system says). */
    private function counts(): array
    {
        return collect($this->api($this->owner, 'GET', 'products')->json())
            ->filter(fn ($p) => $p['track_stock'] && $p['active'])->map(fn ($p) => ['product_id' => $p['id'], 'counted' => $p['stock']])->values()->all();
    }

    private function openCash(User $u): void
    {
        $this->api($u, 'POST', 'cash/open', ['opening_amount' => 100])->assertCreated();
    }

    private function order(User $u, array $items, bool $fire = false, array $extra = []): array
    {
        return $this->api($u, 'POST', 'orders', ['type' => 'counter', 'items' => $items, 'fire' => $fire] + $extra)->assertCreated()->json();
    }

    public function test_inventory_leaves_at_marcha_not_at_payment(): void
    {
        $p = $this->shelfProduct();
        $order = $this->order($this->cajero, [['product_id' => $p['id'], 'quantity' => 2]]);
        $this->assertSame(50.0, $this->stock($p['id']), 'saved but not marchado: stock untouched');

        $this->api($this->cajero, 'POST', "orders/{$order['id']}/fire")->assertOk();
        $this->assertSame(48.0, $this->stock($p['id']));
        $this->api($this->cajero, 'POST', "orders/{$order['id']}/fire")->assertUnprocessable(); // nothing left to send

        $this->openCash($this->cajero);
        $this->api($this->cajero, 'POST', "orders/{$order['id']}/pay", ['payment_method' => 'cash', 'amount_received' => 999])->assertOk();
        $this->assertSame(48.0, $this->stock($p['id']), 'payment must not deduct again');
    }

    public function test_direct_sale_deducts_once_at_payment(): void
    {
        $p = $this->shelfProduct();
        $this->openCash($this->cajero);
        $this->api($this->cajero, 'POST', 'orders', ['type' => 'counter', 'items' => [['product_id' => $p['id'], 'quantity' => 3]],
            'pay' => ['payment_method' => 'cash', 'amount_received' => 999]])->assertCreated();
        $this->assertSame(47.0, $this->stock($p['id']));
    }

    public function test_kitchen_only_sees_items_after_marcha(): void
    {
        $k = $this->kitchenProduct();
        $order = $this->order($this->cajero, [['product_id' => $k['id'], 'quantity' => 1]]);
        $this->assertSame('draft', $order['items'][0]['kitchen_status']);
        $this->assertCount(0, $this->api($this->cajero, 'GET', 'kitchen')->json());

        $this->api($this->cajero, 'POST', "orders/{$order['id']}/fire")->assertOk();
        $this->assertCount(1, $this->api($this->cajero, 'GET', 'kitchen')->json());
    }

    public function test_marchado_items_cannot_be_edited_but_new_ones_can_be_added(): void
    {
        $p = $this->shelfProduct();
        $order = $this->order($this->cajero, [['product_id' => $p['id'], 'quantity' => 1]], fire: true);
        $itemId = $order['items'][0]['id'];

        $this->api($this->cajero, 'PUT', "orders/{$order['id']}/items/{$itemId}", ['quantity' => 5])->assertUnprocessable();
        $this->api($this->cajero, 'DELETE', "orders/{$order['id']}/items/{$itemId}")->assertUnprocessable();

        $o = $this->api($this->cajero, 'POST', "orders/{$order['id']}/items", ['items' => [['product_id' => $p['id'], 'quantity' => 1]]])->assertOk()->json();
        $this->assertCount(2, $o['items'], 'a marchado line is never merged with a new one');
        $new = collect($o['items'])->first(fn ($i) => $i['fired_at'] === null);
        $this->api($this->cajero, 'DELETE', "orders/{$order['id']}/items/{$new['id']}")->assertOk();
    }

    public function test_cancelling_before_marcha_has_no_consequences(): void
    {
        $p = $this->shelfProduct();
        $order = $this->order($this->cajero, [['product_id' => $p['id'], 'quantity' => 2]]);
        $this->api($this->cajero, 'POST', "orders/{$order['id']}/cancel")->assertOk()->assertJsonPath('debt', null);
        $this->assertSame(50.0, $this->stock($p['id']));
        $this->assertSame(0, StaffDebt::withoutGlobalScopes()->count());
    }

    public function test_cancelling_after_marcha_charges_the_worker(): void
    {
        $p = $this->shelfProduct();
        $order = $this->order($this->cajero, [['product_id' => $p['id'], 'quantity' => 2]], fire: true);

        // needs a reason
        $this->api($this->cajero, 'POST', "orders/{$order['id']}/cancel")->assertUnprocessable();
        // a worker cannot waive the charge nor charge somebody else
        $this->api($this->cajero, 'POST', "orders/{$order['id']}/cancel", ['reason' => 'x', 'waive' => true])->assertForbidden();
        $this->api($this->cajero, 'POST', "orders/{$order['id']}/cancel", ['reason' => 'x', 'responsible_user_id' => $this->admin->id])->assertForbidden();

        $res = $this->api($this->cajero, 'POST', "orders/{$order['id']}/cancel", ['reason' => 'El cliente se fue'])->assertOk();
        $this->assertSame($this->cajero->id, $res->json('debt.user_id'));
        $this->assertEqualsWithDelta($p['price'] * 2, $res->json('debt.amount'), 0.001);
        $this->assertSame('cancelled_order', $res->json('debt.kind'));
        $this->assertSame(48.0, $this->stock($p['id']), 'the product left: stock is not given back');
    }

    public function test_an_admin_can_cancel_without_charge_which_becomes_merma(): void
    {
        $p = $this->shelfProduct();
        $order = $this->order($this->cajero, [['product_id' => $p['id'], 'quantity' => 1]], fire: true);

        $res = $this->api($this->admin, 'POST', "orders/{$order['id']}/cancel", ['reason' => 'Error de cocina', 'waive' => true])->assertOk();
        $this->assertNull($res->json('debt'));
        $waste = $this->api($this->admin, 'GET', 'inventory/waste')->assertOk()->json();
        $this->assertCount(1, $waste['items']);
        $this->assertSame('cancelled_order', $waste['items'][0]['reason']);
        $this->assertFalse($waste['items'][0]['stock_adjusted']);
        $this->assertSame(49.0, $this->stock($p['id']), 'stock was already out at marcha; not adjusted twice');
    }

    public function test_debt_is_cleared_only_by_money_or_validated_return(): void
    {
        $p = $this->shelfProduct();
        $order = $this->order($this->cajero, [['product_id' => $p['id'], 'quantity' => 2]], fire: true);
        $debt = $this->api($this->cajero, 'POST', "orders/{$order['id']}/cancel", ['reason' => 'Se fue'])->json('debt');
        $amount = $debt['amount'];

        // the debtor sees it, can report a recovery but cannot settle it
        $this->assertCount(1, $this->api($this->cajero, 'GET', 'debts')->json());
        $this->api($this->cajero, 'POST', "debts/{$debt['id']}/payments", ['amount' => 1, 'method' => 'cash'])->assertForbidden();
        $this->api($this->cajero, 'POST', "debts/{$debt['id']}/validate-recovery")->assertForbidden();
        $this->api($this->cajero, 'POST', "debts/{$debt['id']}/report-recovery", ['note' => 'Lo recuperé'])->assertOk()->assertJsonPath('status', 'recovery_reported');

        // an admin rejects it: still owed
        $this->api($this->admin, 'POST', "debts/{$debt['id']}/reject-recovery", ['note' => 'No está'])->assertOk()->assertJsonPath('status', 'open');

        // partial money payment needs an open cash register and lands in it
        $this->api($this->admin, 'POST', "debts/{$debt['id']}/payments", ['amount' => 1, 'method' => 'cash'])->assertUnprocessable();
        $this->openCash($this->admin);
        $this->api($this->admin, 'POST', "debts/{$debt['id']}/payments", ['amount' => $amount + 5, 'method' => 'cash'])->assertUnprocessable();
        $r = $this->api($this->admin, 'POST', "debts/{$debt['id']}/payments", ['amount' => 1, 'method' => 'cash'])->assertOk();
        $this->assertSame('open', $r->json('status'));
        $this->assertEqualsWithDelta($amount - 1, $r->json('balance'), 0.001);
        $this->assertSame(1.0, (float) $this->api($this->admin, 'GET', 'cash/current')->json('session.cash_in'));

        // money was already received: validating the return too would pay the business twice
        $this->api($this->admin, 'POST', "debts/{$debt['id']}/validate-recovery")->assertUnprocessable();
        // non-cash payments need a reference
        $this->api($this->admin, 'POST', "debts/{$debt['id']}/payments", ['amount' => 1, 'method' => 'transfer'])->assertUnprocessable();
        $this->api($this->admin, 'POST', "debts/{$debt['id']}/payments", ['amount' => $amount - 1, 'method' => 'transfer', 'notes' => 'Op 123'])->assertOk()->assertJsonPath('status', 'paid');
        $this->assertCount(0, $this->api($this->cajero, 'GET', 'debts')->json());
        $this->api($this->admin, 'POST', "debts/{$debt['id']}/payments", ['amount' => 1, 'method' => 'cash'])->assertUnprocessable(); // already settled
        $this->api($this->cajero, 'POST', "debts/{$debt['id']}/report-recovery", ['note' => 'tarde'])->assertUnprocessable(); // a settled debt never comes back
    }

    public function test_validated_return_puts_the_product_back_and_clears_the_debt(): void
    {
        $p = $this->shelfProduct();
        $order = $this->order($this->cajero, [['product_id' => $p['id'], 'quantity' => 2]], fire: true);
        $debt = $this->api($this->cajero, 'POST', "orders/{$order['id']}/cancel", ['reason' => 'Se fue'])->json('debt');
        $this->assertSame(48.0, $this->stock($p['id']));

        $v = $this->api($this->admin, 'POST', "debts/{$debt['id']}/validate-recovery", ['note' => 'Recibido'])->assertOk();
        $this->assertSame('returned', $v->json('status'));
        $this->assertSame(50.0, $this->stock($p['id']));
        $this->assertCount(0, $this->api($this->cajero, 'GET', 'debts')->json());
        $this->assertCount(1, $this->api($this->cajero, 'GET', 'debts?status=all')->json());
    }

    public function test_workers_cannot_take_payments_or_zero_the_bill_and_only_the_owner_names_admins(): void
    {
        $mesero = User::factory()->create();
        $this->biz->users()->attach($mesero->id, ['role' => 'mesero']);
        $p = $this->shelfProduct();
        $this->openCash($this->cajero);

        // a mesero cannot charge through the embedded "pay" of POST orders
        $this->api($mesero, 'POST', 'orders', ['type' => 'counter', 'items' => [['product_id' => $p['id'], 'quantity' => 1]],
            'pay' => ['payment_method' => 'cash', 'amount_received' => 999]])->assertForbidden();

        // nor give discounts at all (a discount can hide a marchado sale): only owner/admin
        $order = $this->order($mesero, [['product_id' => $p['id'], 'quantity' => 1]], fire: true);
        $this->api($mesero, 'PUT', "orders/{$order['id']}", ['discount' => 1])->assertUnprocessable();
        $this->api($this->cajero, 'POST', "orders/{$order['id']}/pay", ['payment_method' => 'cash', 'discount' => 1])->assertUnprocessable();
        $this->api($this->admin, 'PUT', "orders/{$order['id']}", ['discount' => $p['price']])->assertOk()->assertJsonPath('discount_by', $this->admin->id);
        // the cashier can still charge it with the admin's discount kept as it is
        $this->api($this->cajero, 'POST', "orders/{$order['id']}/pay", ['payment_method' => 'cash', 'discount' => $p['price']])->assertOk();

        // an admin cannot create a second admin (to settle their own debts)
        Sanctum::actingAs($this->admin);
        $this->postJson("/api/businesses/{$this->biz->slug}/members", ['kind' => 'staff', 'name' => 'X', 'username' => 'otro', 'password' => 'password123', 'role' => 'admin'])->assertForbidden();
        $this->postJson("/api/businesses/{$this->biz->slug}/members", ['kind' => 'staff', 'name' => 'X', 'username' => 'otro', 'password' => 'password123', 'role' => 'cajero'])->assertCreated();
        Sanctum::actingAs($this->owner);
        $this->postJson("/api/businesses/{$this->biz->slug}/members", ['kind' => 'staff', 'name' => 'Y', 'username' => 'otro2', 'password' => 'password123', 'role' => 'admin'])->assertCreated();
    }

    public function test_a_worker_with_open_debts_cannot_be_removed_and_the_register_closes_once(): void
    {
        $p = $this->shelfProduct();
        $order = $this->order($this->cajero, [['product_id' => $p['id'], 'quantity' => 1]], fire: true);
        $this->api($this->cajero, 'POST', "orders/{$order['id']}/cancel", ['reason' => 'x'])->assertOk();

        Sanctum::actingAs($this->owner);
        $this->deleteJson("/api/businesses/{$this->biz->slug}/members/{$this->cajero->id}")->assertUnprocessable();

        $this->openCash($this->cajero);
        $this->api($this->cajero, 'POST', 'cash/close', ['closing_amount' => 100, 'counts' => $this->counts()])->assertOk();
        $this->api($this->cajero, 'POST', 'cash/close', ['closing_amount' => 100, 'counts' => $this->counts()])->assertUnprocessable();
    }

    public function test_paying_the_full_amount_closes_the_debt_and_an_admin_cannot_settle_their_own(): void
    {
        $p = $this->shelfProduct();
        $order = $this->order($this->admin, [['product_id' => $p['id'], 'quantity' => 1]], fire: true);
        $debt = $this->api($this->admin, 'POST', "orders/{$order['id']}/cancel", ['reason' => 'Se fue'])->json('debt');
        $this->openCash($this->owner);

        $this->api($this->admin, 'POST', "debts/{$debt['id']}/payments", ['amount' => $debt['amount'], 'method' => 'cash'])->assertForbidden();
        $this->api($this->owner, 'POST', "debts/{$debt['id']}/payments", ['amount' => $debt['amount'], 'method' => 'transfer', 'notes' => 'Op 1'])->assertOk()->assertJsonPath('status', 'paid');
    }

    public function test_cash_shortage_at_close_becomes_a_debt_of_the_shift_holder(): void
    {
        $this->openCash($this->cajero);
        $res = $this->api($this->cajero, 'POST', 'cash/close', ['closing_amount' => 90, 'counts' => $this->counts()])->assertOk(); // expected 100
        $this->assertSame('cash_shortage', $res->json('debt.kind'));
        $this->assertSame($this->cajero->id, $res->json('debt.user_id'));
        $this->assertEqualsWithDelta(10, $res->json('debt.amount'), 0.001);

        // cash shortage cannot be "recovered" with a product
        $this->api($this->cajero, 'POST', 'debts/'.$res->json('debt.id').'/report-recovery', ['note' => 'x'])->assertUnprocessable();

        // surplus and exact counts create nothing; an admin may choose who answers
        $this->openCash($this->admin);
        $this->assertNull($this->api($this->admin, 'POST', 'cash/close', ['closing_amount' => 120, 'counts' => $this->counts()])->json('debt'));
        $this->openCash($this->cajero);
        $r = $this->api($this->admin, 'POST', 'cash/close', ['closing_amount' => 50, 'responsible_user_id' => $this->admin->id, 'counts' => $this->counts()])->assertOk();
        $this->assertSame($this->admin->id, $r->json('debt.user_id'));
    }

    public function test_stock_count_shortage_with_a_responsible_creates_a_debt_and_waste_is_registered(): void
    {
        $p = $this->shelfProduct();

        // count without a responsible: only the adjustment
        $this->api($this->admin, 'POST', "products/{$p['id']}/stock", ['type' => 'adjust', 'quantity' => 48])->assertOk();
        $this->assertSame(0, StaffDebt::withoutGlobalScopes()->count());

        // count with a responsible: 5 missing -> debt valued at the sale price
        $this->api($this->admin, 'POST', "products/{$p['id']}/stock", ['type' => 'adjust', 'quantity' => 43, 'responsible_user_id' => $this->cajero->id])->assertOk();
        $debt = $this->api($this->admin, 'GET', 'debts')->json()[0];
        $this->assertSame('stock_shortage', $debt['kind']);
        $this->assertSame($this->cajero->id, $debt['user_id']);
        $this->assertEqualsWithDelta(5 * $p['price'], $debt['amount'], 0.001);
        $this->api($this->admin, 'POST', "products/{$p['id']}/stock", ['type' => 'in', 'quantity' => 1, 'responsible_user_id' => $this->cajero->id])->assertUnprocessable();

        // merma takes stock out and is listed with its cost
        $this->api($this->admin, 'POST', "products/{$p['id']}/waste", ['quantity' => 3, 'reason' => 'expired'])->assertCreated();
        $this->assertSame(40.0, $this->stock($p['id']));
        $this->api($this->admin, 'POST', "products/{$p['id']}/waste", ['quantity' => 1, 'reason' => 'nonsense'])->assertUnprocessable();
        $this->api($this->cajero, 'POST', "products/{$p['id']}/waste", ['quantity' => 1, 'reason' => 'expired'])->assertForbidden();
        $this->assertCount(1, $this->api($this->admin, 'GET', 'inventory/waste')->json('items'));
    }

    public function test_a_responsible_must_belong_to_the_business(): void
    {
        $stranger = User::factory()->create();
        $p = $this->shelfProduct();
        $this->api($this->admin, 'POST', "products/{$p['id']}/stock", ['type' => 'adjust', 'quantity' => 1, 'responsible_user_id' => $stranger->id])->assertUnprocessable();
    }

    public function test_debts_are_isolated_per_business_and_per_worker(): void
    {
        $p = $this->shelfProduct();
        $order = $this->order($this->cajero, [['product_id' => $p['id'], 'quantity' => 1]], fire: true);
        $this->api($this->cajero, 'POST', "orders/{$order['id']}/cancel", ['reason' => 'x'])->assertOk();

        // a sibling business of the same owner sees none of it
        Sanctum::actingAs($this->owner);
        $other = $this->postJson('/api/businesses', ['name' => 'Cantina Dos', 'type' => 'cantina', 'demo_data' => true])->assertCreated()->json('slug');
        $this->assertCount(0, $this->getJson("/api/b/{$other}/debts?status=all")->assertOk()->json());

        // the admin sees everyone's, another worker only theirs
        $this->assertCount(1, $this->api($this->admin, 'GET', 'debts')->json());
        $this->assertCount(0, $this->api($this->owner, 'GET', 'debts?user_id='.$this->admin->id)->json());
        $this->assertSame(1, count($this->api($this->admin, 'GET', 'debts/summary')->json('by_user')));
        $this->api($this->cajero, 'GET', 'debts/summary')->assertForbidden();
    }
}
