<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\Tenant\Customer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Pending items 2.5 (staff debt payments by card/transfer: proof + confirmation) and 4.13 (abonos tied to credit orders). */
class PendingDebtsCreditTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    private User $owner;

    private User $cajero;

    private User $admin;

    private User $mesero;

    private Business $biz;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/gp-tests-'.uniqid();
        File::ensureDirectoryExists($this->dir);
        config(['tenancy.sqlite_path' => $this->dir, 'tenancy.driver' => 'sqlite']);
        Storage::fake('local');

        $this->owner = User::factory()->create();
        $this->cajero = User::factory()->create();
        $this->admin = User::factory()->create();
        $this->mesero = User::factory()->create();

        Sanctum::actingAs($this->owner);
        $slug = $this->postJson('/api/businesses', ['name' => 'Cantina Uno', 'type' => 'cantina', 'demo_data' => true])->assertCreated()->json('slug');
        $this->biz = Business::where('slug', $slug)->firstOrFail();
        $this->biz->users()->attach($this->cajero->id, ['role' => 'cajero']);
        $this->biz->users()->attach($this->admin->id, ['role' => 'admin']);
        $this->biz->users()->attach($this->mesero->id, ['role' => 'mesero']);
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

    /** Multipart request (file uploads). */
    private function upload(User $u, string $path, array $body)
    {
        Sanctum::actingAs($u);

        return $this->post("/api/b/{$this->biz->slug}/".$path, $body, ['Accept' => 'application/json']);
    }

    private function shelf(): array
    {
        return collect($this->api($this->owner, 'GET', 'products')->json())->first(fn ($p) => $p['track_stock'] && ! $p['send_to_kitchen'] && ! $p['is_ingredient']);
    }

    /** A debt of $who: an order they marchan and then cancel. */
    private function debtOf(User $who, int $quantity = 2): array
    {
        $p = $this->shelf();
        $order = $this->api($who, 'POST', 'orders', ['type' => 'counter', 'items' => [['product_id' => $p['id'], 'quantity' => $quantity]], 'fire' => true])->assertCreated()->json();

        return $this->api($who, 'POST', "orders/{$order['id']}/cancel", ['reason' => 'Se fue'])->assertOk()->json('debt');
    }

    private function debt(int $id): array
    {
        return collect($this->api($this->owner, 'GET', 'debts?status=all')->json())->firstWhere('id', $id);
    }

    // ------------------------------------------------------------------ 2.5

    public function test_a_workers_transfer_payment_waits_for_the_admin_and_carries_a_private_proof(): void
    {
        $debt = $this->debtOf($this->cajero);
        $amount = (float) $debt['amount'];

        // cash is still received only by owner/admin at the register; nobody pays someone else's debt
        $this->api($this->cajero, 'POST', "debts/{$debt['id']}/payments", ['amount' => 1, 'method' => 'cash'])->assertForbidden();
        $this->api($this->mesero, 'POST', "debts/{$debt['id']}/payments", ['amount' => 1, 'method' => 'transfer', 'notes' => 'Op 1'])->assertForbidden();
        $this->api($this->cajero, 'POST', "debts/{$debt['id']}/payments", ['amount' => 1, 'method' => 'transfer'])->assertUnprocessable(); // reference

        // proof: image or PDF up to 5 MB
        $this->upload($this->cajero, "debts/{$debt['id']}/payments", ['amount' => 1, 'method' => 'transfer', 'notes' => 'Op 1',
            'proof' => UploadedFile::fake()->create('virus.exe', 10, 'application/octet-stream')])->assertUnprocessable()->assertJsonValidationErrors('proof');
        $this->upload($this->cajero, "debts/{$debt['id']}/payments", ['amount' => 1, 'method' => 'transfer', 'notes' => 'Op 1',
            'proof' => UploadedFile::fake()->create('grande.pdf', 6000, 'application/pdf')])->assertUnprocessable()->assertJsonValidationErrors('proof');

        $r = $this->upload($this->cajero, "debts/{$debt['id']}/payments", ['amount' => $amount, 'method' => 'transfer', 'notes' => 'Op 555',
            'proof' => UploadedFile::fake()->image('comprobante.jpg')])->assertOk();
        $this->assertSame('open', $r->json('status'), 'a pending payment does not reduce the debt');
        $this->assertEqualsWithDelta($amount, $r->json('balance'), 0.001);
        $this->assertEqualsWithDelta($amount, $r->json('pending_amount'), 0.001);
        $payment = $r->json('payments.0');
        $this->assertSame('pending', $payment['status']);
        $this->assertTrue($payment['has_proof']);
        $this->assertArrayNotHasKey('proof_path', $payment, 'the storage path is never exposed');
        $files = Storage::disk('local')->allFiles('debt-proofs/business-'.$this->biz->id);
        $this->assertCount(1, $files, 'stored privately, in the folder of the business');

        // nothing more can be reported over what is already pending
        $this->api($this->cajero, 'POST', "debts/{$debt['id']}/payments", ['amount' => 1, 'method' => 'card', 'notes' => 'X'])->assertUnprocessable();

        // the proof: the debtor and owner/admin only
        $this->api($this->cajero, 'GET', "debts/{$debt['id']}/payments/{$payment['id']}/proof")->assertOk();
        $this->api($this->admin, 'GET', "debts/{$debt['id']}/payments/{$payment['id']}/proof")->assertOk();
        $this->api($this->mesero, 'GET', "debts/{$debt['id']}/payments/{$payment['id']}/proof")->assertForbidden();

        // owner/admin see the pending confirmations; workers cannot confirm
        $this->api($this->cajero, 'GET', 'debts/pending-payments')->assertForbidden();
        $pending = $this->api($this->admin, 'GET', 'debts/pending-payments')->assertOk()->json();
        $this->assertCount(1, $pending);
        $this->assertSame($this->cajero->name, $pending[0]['debtor_name']);
        $this->api($this->cajero, 'POST', "debts/{$debt['id']}/payments/{$payment['id']}/confirm")->assertForbidden();

        // a pending payment blocks validating the return of the product
        $this->api($this->admin, 'POST', "debts/{$debt['id']}/validate-recovery")->assertUnprocessable();

        $c = $this->api($this->admin, 'POST', "debts/{$debt['id']}/payments/{$payment['id']}/confirm")->assertOk();
        $this->assertSame('paid', $c->json('status'));
        $this->assertSame('confirmed', $c->json('payments.0.status'));
        $this->assertSame($this->admin->id, $c->json('payments.0.reviewed_by'));
        $this->api($this->admin, 'POST', "debts/{$debt['id']}/payments/{$payment['id']}/confirm")->assertUnprocessable(); // reviewed already
        $this->assertCount(0, $this->api($this->admin, 'GET', 'debts/pending-payments')->json());
    }

    public function test_a_rejected_payment_needs_a_reason_and_leaves_the_debt_as_it_was(): void
    {
        $debt = $this->debtOf($this->cajero);
        $payment = $this->api($this->cajero, 'POST', "debts/{$debt['id']}/payments", ['amount' => 1, 'method' => 'card', 'notes' => 'Voucher 9'])
            ->assertOk()->json('payments.0');

        $this->api($this->admin, 'POST', "debts/{$debt['id']}/payments/{$payment['id']}/reject")->assertUnprocessable();
        $r = $this->api($this->admin, 'POST', "debts/{$debt['id']}/payments/{$payment['id']}/reject", ['note' => 'No llegó la transferencia'])->assertOk();
        $this->assertSame('rejected', $r->json('payments.0.status'));
        $this->assertSame('No llegó la transferencia', $r->json('payments.0.review_note'));
        $this->assertEqualsWithDelta((float) $debt['amount'], $r->json('balance'), 0.001);
        $this->assertEqualsWithDelta(0, $r->json('pending_amount'), 0.001);
    }

    public function test_an_admin_paying_someone_elses_debt_counts_now_but_their_own_waits_for_another(): void
    {
        // admin registering another worker's transfer: confirmed right away (as before)
        $debt = $this->debtOf($this->cajero);
        $this->api($this->admin, 'POST', "debts/{$debt['id']}/payments", ['amount' => $debt['amount'], 'method' => 'transfer', 'notes' => 'Op 1'])
            ->assertOk()->assertJsonPath('status', 'paid')->assertJsonPath('payments.0.status', 'confirmed');

        // the admin's own debt: cash forbidden, transfer pending, only the owner (or another admin) confirms
        $own = $this->debtOf($this->admin);
        $this->api($this->owner, 'POST', 'cash/open', ['opening_amount' => 0])->assertCreated();
        $this->api($this->admin, 'POST', "debts/{$own['id']}/payments", ['amount' => 1, 'method' => 'cash'])->assertForbidden();
        $payment = $this->api($this->admin, 'POST', "debts/{$own['id']}/payments", ['amount' => $own['amount'], 'method' => 'transfer', 'notes' => 'Op 2'])
            ->assertOk()->assertJsonPath('payments.0.status', 'pending')->json('payments.0');
        $this->api($this->admin, 'POST', "debts/{$own['id']}/payments/{$payment['id']}/confirm")->assertForbidden();
        $this->api($this->owner, 'POST', "debts/{$own['id']}/payments/{$payment['id']}/confirm")->assertOk()->assertJsonPath('status', 'paid');
    }

    // ------------------------------------------------------------------ 4.13

    private function customer(float $limit = 10000): array
    {
        return $this->api($this->cajero, 'POST', 'customers', ['name' => 'Doña Rosa', 'credit_limit' => $limit])->assertCreated()->json();
    }

    /** A credit sale already closed ("a crédito") of $qty units. */
    private function creditSale(array $c, array $p, int $qty): array
    {
        $o = $this->api($this->cajero, 'POST', 'orders', ['type' => 'counter', 'customer_id' => $c['id'], 'items' => [['product_id' => $p['id'], 'quantity' => $qty]]])->assertCreated()->json();
        $this->api($this->cajero, 'POST', "orders/{$o['id']}/pay", ['payment_method' => 'credit'])->assertOk();

        return $o;
    }

    private function detail(array $c): array
    {
        return $this->api($this->cajero, 'GET', "customers/{$c['id']}")->assertOk()->json();
    }

    private function remaining(array $detail, int $orderId): float
    {
        return (float) collect($detail['credit_orders'])->concat($detail['open_orders'])->firstWhere('id', $orderId)['debt']['remaining'];
    }

    public function test_an_abono_without_a_chosen_order_pays_the_oldest_first(): void
    {
        $p = $this->shelf();
        $price = (float) $p['price'];
        $c = $this->customer();
        $this->api($this->cajero, 'POST', 'cash/open', ['opening_amount' => 0])->assertCreated();
        $old = $this->creditSale($c, $p, 2);
        $new = $this->creditSale($c, $p, 1);

        $this->api($this->cajero, 'POST', "customers/{$c['id']}/payments", ['amount' => $price * 2.5, 'method' => 'cash'])->assertOk();

        $d = $this->detail($c);
        $this->assertEqualsWithDelta($price * 0.5, $d['customer']['balance'], 0.001);
        $this->assertEqualsWithDelta(0, $this->remaining($d, $old['id']), 0.001);
        $this->assertSame('paid', collect($d['credit_orders'])->firstWhere('id', $old['id'])['debt']['state']);
        $this->assertEqualsWithDelta($price * 0.5, $this->remaining($d, $new['id']), 0.001);
        $this->assertSame('partial', collect($d['credit_orders'])->firstWhere('id', $new['id'])['debt']['state']);
        $this->assertSame([$new['id']], collect($d['debt_orders'])->pluck('order_id')->all());
        $this->assertCount(2, $d['payments'][0]['applied_to']);
    }

    public function test_an_abono_can_pay_a_chosen_order_and_must_belong_to_the_customer(): void
    {
        $p = $this->shelf();
        $price = (float) $p['price'];
        $c = $this->customer();
        $other = $this->api($this->cajero, 'POST', 'customers', ['name' => 'Otro', 'credit_limit' => 1000])->json();
        $this->api($this->cajero, 'POST', 'cash/open', ['opening_amount' => 0])->assertCreated();
        $old = $this->creditSale($c, $p, 2);
        $new = $this->creditSale($c, $p, 1);
        $foreign = $this->creditSale($other, $p, 1);

        $this->api($this->cajero, 'POST', "customers/{$c['id']}/payments", ['amount' => 1, 'method' => 'transfer', 'order_ids' => [$foreign['id']]])->assertUnprocessable();

        $this->api($this->cajero, 'POST', "customers/{$c['id']}/payments", ['amount' => $price, 'method' => 'transfer', 'notes' => 'Op 1', 'order_ids' => [$new['id']]])->assertOk();
        $d = $this->detail($c);
        $this->assertEqualsWithDelta(0, $this->remaining($d, $new['id']), 0.001);
        $this->assertEqualsWithDelta($price * 2, $this->remaining($d, $old['id']), 0.001, 'the older order is untouched');

        // a paid order cannot be chosen again
        $this->api($this->cajero, 'POST', "customers/{$c['id']}/payments", ['amount' => 1, 'method' => 'card', 'order_ids' => [$new['id']]])->assertUnprocessable();
    }

    public function test_an_abono_to_an_order_por_cobrar_lowers_what_the_pos_charges_and_a_cancel_gives_it_back(): void
    {
        $p = $this->shelf();
        $price = (float) $p['price'];
        $c = $this->customer();
        $this->api($this->cajero, 'POST', 'cash/open', ['opening_amount' => 0])->assertCreated();
        $open = $this->api($this->cajero, 'POST', 'orders', ['type' => 'delivery', 'customer_id' => $c['id'], 'items' => [['product_id' => $p['id'], 'quantity' => 2]], 'fire' => true])->assertCreated()->json();

        $this->api($this->cajero, 'POST', "customers/{$c['id']}/payments", ['amount' => $price, 'method' => 'cash', 'order_ids' => [$open['id']]])->assertOk();
        $d = $this->detail($c);
        $this->assertEqualsWithDelta($price, $d['customer']['balance'], 0.001);
        $this->assertEqualsWithDelta($price, $this->remaining($d, $open['id']), 0.001);
        $this->assertEqualsWithDelta($price, $d['open_orders'][0]['credit_amount'], 0.001);

        // "Cobrar" in the POS: only what is left goes through the register and the debt is cleared once
        $this->api($this->cajero, 'POST', "orders/{$open['id']}/pay", ['payment_method' => 'cash', 'amount_received' => $price - 1])->assertUnprocessable();
        $this->api($this->cajero, 'POST', "orders/{$open['id']}/pay", ['payment_method' => 'cash', 'amount_received' => $price])->assertOk();
        $this->assertEqualsWithDelta(0, Customer::withoutGlobalScopes()->find($c['id'])->balance, 0.001);
        $session = $this->api($this->cajero, 'GET', 'cash/current')->json('session');
        $this->assertEqualsWithDelta($price, $session['sales_by_method']['cash']['total'], 0.001, 'the abono is not counted twice as a sale');

        // an abono on an order that is then cancelled becomes saldo a favor
        $other = $this->api($this->cajero, 'POST', 'orders', ['type' => 'delivery', 'customer_id' => $c['id'], 'items' => [['product_id' => $p['id'], 'quantity' => 1]], 'fire' => true])->json();
        $this->api($this->cajero, 'POST', "customers/{$c['id']}/payments", ['amount' => $price, 'method' => 'cash'])->assertOk(); // FIFO: the only order
        $this->api($this->cajero, 'POST', "orders/{$other['id']}/cancel", ['reason' => 'Error'])->assertOk();
        $cust = Customer::withoutGlobalScopes()->find($c['id']);
        $this->assertEqualsWithDelta(0, $cust->balance, 0.001);
        $this->assertEqualsWithDelta($price, $cust->fund, 0.001);
    }

    public function test_older_abonos_without_orders_show_as_paid_on_the_oldest_credit_sales(): void
    {
        $p = $this->shelf();
        $price = (float) $p['price'];
        $c = $this->customer();
        $this->api($this->cajero, 'POST', 'cash/open', ['opening_amount' => 0])->assertCreated();
        $old = $this->creditSale($c, $p, 1);
        $new = $this->creditSale($c, $p, 1);
        // an abono from before abonos were tied to orders: only the balance went down
        Customer::withoutGlobalScopes()->whereKey($c['id'])->update(['balance' => $price]);

        $d = $this->detail($c);
        $this->assertEqualsWithDelta(0, $this->remaining($d, $old['id']), 0.001);
        $this->assertEqualsWithDelta($price, $this->remaining($d, $new['id']), 0.001);
        $this->assertEqualsWithDelta($d['customer']['balance'], collect($d['debt_orders'])->sum('remaining'), 0.001, 'the orders add up to the balance');
    }

    public function test_an_abono_on_an_order_por_cobrar_closed_on_credit_keeps_its_remaining(): void
    {
        $p = $this->shelf();
        $price = (float) $p['price'];
        $c = $this->customer();
        $this->api($this->cajero, 'POST', 'cash/open', ['opening_amount' => 0])->assertCreated();
        $open = $this->api($this->cajero, 'POST', 'orders', ['type' => 'delivery', 'customer_id' => $c['id'], 'items' => [['product_id' => $p['id'], 'quantity' => 3]], 'fire' => true])->assertCreated()->json();
        $this->api($this->cajero, 'POST', "customers/{$c['id']}/payments", ['amount' => $price, 'method' => 'cash'])->assertOk();

        // closed "a crédito" afterwards: the abono is not added again to the debt
        $this->api($this->cajero, 'POST', "orders/{$open['id']}/pay", ['payment_method' => 'credit'])->assertOk();
        $d = $this->detail($c);
        $this->assertEqualsWithDelta($price * 2, $d['customer']['balance'], 0.001);
        $row = collect($d['credit_orders'])->firstWhere('id', $open['id'])['debt'];
        $this->assertEqualsWithDelta($price * 3, $row['original'], 0.001);
        $this->assertEqualsWithDelta($price, $row['paid'], 0.001);
        $this->assertEqualsWithDelta($price * 2, $row['remaining'], 0.001);
        $this->assertSame('partial', $row['state']);
        $this->assertEqualsWithDelta($d['customer']['balance'], collect($d['debt_orders'])->sum('remaining'), 0.001);
    }

    public function test_what_an_abono_prepaid_over_the_final_total_goes_back_to_the_fund(): void
    {
        $p = $this->shelf();
        $price = (float) $p['price'];
        $c = $this->customer();
        $this->api($this->owner, 'POST', 'cash/open', ['opening_amount' => 0])->assertCreated();
        $open = $this->api($this->cajero, 'POST', 'orders', ['type' => 'delivery', 'customer_id' => $c['id'], 'items' => [['product_id' => $p['id'], 'quantity' => 2]], 'fire' => true])->assertCreated()->json();
        $this->api($this->cajero, 'POST', "customers/{$c['id']}/payments", ['amount' => $price * 2, 'method' => 'cash', 'order_ids' => [$open['id']]])->assertOk();

        // the owner then discounts one unit: the order costs less than what was prepaid
        $this->api($this->owner, 'POST', "orders/{$open['id']}/pay", ['payment_method' => 'cash', 'discount' => $price, 'amount_received' => 0])->assertOk();
        $cust = Customer::withoutGlobalScopes()->find($c['id']);
        $this->assertEqualsWithDelta(0, $cust->balance, 0.001);
        $this->assertEqualsWithDelta($price, $cust->fund, 0.001, 'the excess is saldo a favor, not lost');
    }
}
