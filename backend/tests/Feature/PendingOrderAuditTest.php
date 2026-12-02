<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\Tenant\Order;
use App\Models\Tenant\OrderEvent;
use App\Models\User;
use App\Services\OrderCancellation;
use App\Services\TenantManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/**
 * Pending 2.2, 3.1 and 3.8: audit trail of orders (edits after marchar, kitchen states, variations,
 * cancellations), the suspicious "prepare and cancel" report, and the shared lock order.
 */
class PendingOrderAuditTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    private User $owner;

    private User $cajero;

    private User $cocina;

    private User $admin;

    private Business $biz;

    private array $dish;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/gp-tests-'.uniqid();
        File::ensureDirectoryExists($this->dir);
        config(['tenancy.sqlite_path' => $this->dir, 'tenancy.driver' => 'sqlite']);

        $this->owner = User::factory()->create(['name' => 'Dueña']);
        Sanctum::actingAs($this->owner);
        $slug = $this->postJson('/api/businesses', ['name' => 'Restaurante Audit', 'type' => 'restaurante', 'demo_data' => true])->assertCreated()->json('slug');
        $this->biz = Business::where('slug', $slug)->firstOrFail();

        foreach (['cajero' => 'cajero', 'cocina' => 'cocina', 'admin' => 'admin'] as $prop => $role) {
            $this->{$prop} = User::factory()->create(['name' => ucfirst($role)]);
            $this->biz->users()->attach($this->{$prop}->id, ['role' => $role]);
        }

        $this->dish = collect($this->api($this->owner, 'GET', 'products')->json())->first(fn ($p) => $p['send_to_kitchen']);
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

    private function order(User $u, bool $fire = true, array $extra = []): array
    {
        return $this->api($u, 'POST', 'orders', ['type' => 'counter', 'items' => [['product_id' => $this->dish['id'], 'quantity' => 1]], 'fire' => $fire] + $extra)
            ->assertCreated()->json();
    }

    private function events(int $orderId, ?string $type = null): array
    {
        $events = $this->api($this->admin, 'GET', "orders/{$orderId}/events")->assertOk()->json('events');

        return array_values(array_filter($events, fn ($e) => ! $type || $e['type'] === $type));
    }

    public function test_edits_after_marcha_are_audited_with_who_and_old_and_new_values(): void
    {
        $tables = $this->api($this->cajero, 'GET', 'tables')->json();
        $order = $this->api($this->cajero, 'POST', 'orders', ['type' => 'table', 'table_id' => $tables[0]['id'], 'notes' => 'Ventana',
            'items' => [['product_id' => $this->dish['id'], 'quantity' => 1]]])->assertCreated()->json();

        // before marchar an edit is not part of the trail, but who edited is kept
        $this->api($this->cajero, 'PUT', "orders/{$order['id']}", ['notes' => 'Terraza'])->assertOk()->assertJsonPath('updated_by', $this->cajero->id);
        $this->assertSame([], $this->events($order['id'], 'edit'));

        $this->api($this->cajero, 'POST', "orders/{$order['id']}/fire")->assertOk();
        $this->assertCount(1, $this->events($order['id'], 'fired'));

        $this->api($this->cajero, 'PUT', "orders/{$order['id']}", ['notes' => 'Sin cebolla', 'table_id' => $tables[1]['id']])->assertOk();
        $this->api($this->admin, 'PUT', "orders/{$order['id']}", ['discount' => 1.5])->assertOk()->assertJsonPath('updated_by', $this->admin->id);
        // saving the same values again is not an edit
        $this->api($this->cajero, 'PUT', "orders/{$order['id']}", ['notes' => 'Sin cebolla'])->assertOk();

        $edits = collect($this->events($order['id'], 'edit'))->keyBy(fn ($e) => $e['data']['field']);
        $this->assertEqualsCanonicalizing(['notes', 'table_id', 'discount'], $edits->keys()->all());
        $this->assertSame(['Terraza', 'Sin cebolla', 'Cajero'], [$edits['notes']['from'], $edits['notes']['to'], $edits['notes']['user_name']]);
        $this->assertSame([$tables[0]['name'], $tables[1]['name']], [$edits['table_id']['from'], $edits['table_id']['to']]);
        $this->assertSame(['0.00', '1.50', $this->admin->id], [$edits['discount']['from'], $edits['discount']['to'], $edits['discount']['user_id']]);

        // the trail is for the owner/admin only
        $this->api($this->cajero, 'GET', "orders/{$order['id']}/events")->assertForbidden();
        $this->api($this->owner, 'GET', "orders/{$order['id']}/events")->assertOk();
    }

    public function test_kitchen_state_changes_are_logged_with_who_and_from_to(): void
    {
        $order = $this->order($this->cajero);
        $id = $order['items'][0]['id'];

        $this->api($this->cocina, 'PUT', "kitchen/items/{$id}", ['kitchen_status' => 'preparing'])->assertOk();
        $this->api($this->cocina, 'PUT', "kitchen/items/{$id}", ['kitchen_status' => 'preparing'])->assertOk(); // no change, no entry
        $this->api($this->cocina, 'PUT', "kitchen/items/{$id}", ['kitchen_status' => 'ready'])->assertOk();
        $this->api($this->admin, 'PUT', "kitchen/items/{$id}", ['kitchen_status' => 'preparing'])->assertOk(); // admin steps back

        $moves = $this->events($order['id'], 'kitchen_status');
        $this->assertSame([['pending', 'preparing', $this->cocina->id], ['preparing', 'ready', $this->cocina->id], ['ready', 'preparing', $this->admin->id]],
            array_map(fn ($e) => [$e['from'], $e['to'], $e['user_id']], $moves));
        $this->assertTrue($moves[2]['data']['back']);
        $this->assertSame($id, $moves[0]['order_item_id']);

        // charging the order serves what is left on the screen: logged as done by the cashier
        $this->api($this->cajero, 'POST', 'cash/open', ['opening_amount' => 0])->assertCreated();
        $this->api($this->cajero, 'POST', "orders/{$order['id']}/pay", ['payment_method' => 'cash', 'amount_received' => 9999])->assertOk();
        $last = collect($this->events($order['id'], 'kitchen_status'))->last();
        $this->assertSame(['preparing', 'served', $this->cajero->id], [$last['from'], $last['to'], $last['user_id']]);
        $this->assertCount(1, $this->events($order['id'], 'paid'));
    }

    public function test_an_admin_steps_back_only_one_kitchen_state_at_a_time(): void
    {
        $order = $this->order($this->cajero);
        $id = $order['items'][0]['id'];
        $this->api($this->cocina, 'PUT', "kitchen/items/{$id}", ['kitchen_status' => 'served'])->assertOk();

        // a delivered line (charged on cancel) cannot jump back to "pendiente" (free on cancel)
        $this->api($this->admin, 'PUT', "kitchen/items/{$id}", ['kitchen_status' => 'pending'])->assertUnprocessable();
        $this->api($this->owner, 'PUT', "kitchen/items/{$id}", ['kitchen_status' => 'preparing'])->assertUnprocessable();
        $this->api($this->admin, 'PUT', "kitchen/items/{$id}", ['kitchen_status' => 'ready'])->assertOk();

        $moves = $this->events($order['id'], 'kitchen_status');
        $this->assertSame([['pending', 'served'], ['served', 'ready']], array_map(fn ($e) => [$e['from'], $e['to']], $moves));
        $this->assertTrue($moves[1]['data']['back']);
    }

    public function test_a_variation_change_needs_a_reason_and_is_logged(): void
    {
        $flour = $this->api($this->owner, 'POST', 'products', ['name' => 'Harina', 'price' => 0, 'cost' => 0.01, 'stock' => 1000, 'is_ingredient' => true, 'unit' => 'g'])->json();
        $milk = $this->api($this->owner, 'POST', 'products', ['name' => 'Leche', 'price' => 0, 'cost' => 0.01, 'stock' => 1000, 'is_ingredient' => true, 'unit' => 'ml'])->json();
        $this->api($this->admin, 'POST', 'recipes', ['product_id' => $this->dish['id'], 'items' => [['ingredient_id' => $flour['id'], 'quantity' => 100]]])->assertCreated();
        $var = $this->api($this->admin, 'POST', 'recipes', ['product_id' => $this->dish['id'], 'name' => 'Con leche', 'items' => [['ingredient_id' => $milk['id'], 'quantity' => 50]]])->assertCreated()->json();

        $order = $this->order($this->cajero);
        $id = $order['items'][0]['id'];
        $this->api($this->cocina, 'PUT', "kitchen/items/{$id}/recipe", ['recipe_id' => $var['id']])->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->api($this->cocina, 'PUT', "kitchen/items/{$id}/recipe", ['recipe_id' => $var['id'], 'reason' => 'Se acabó la harina'])->assertOk();

        $change = $this->events($order['id'], 'variation');
        $this->assertCount(1, $change);
        $this->assertSame([$var['name'], 'Se acabó la harina', $this->cocina->id, $var['id']],
            [$change[0]['to'], $change[0]['reason'], $change[0]['user_id'], $change[0]['data']['to_recipe_id']]);
        $this->assertNotNull($change[0]['from']);
    }

    public function test_cancellations_are_logged_per_line_with_the_state_they_had(): void
    {
        $order = $this->order($this->cajero);
        $this->api($this->cocina, 'PUT', 'kitchen/items/'.$order['items'][0]['id'], ['kitchen_status' => 'preparing'])->assertOk();
        $this->api($this->cajero, 'POST', "orders/{$order['id']}/cancel", ['reason' => 'Se fueron'])->assertOk();

        $line = $this->events($order['id'], 'item_cancelled');
        $this->assertSame(['preparing', 'merma', 'Se fueron', $this->cajero->id], [$line[0]['from'], $line[0]['to'], $line[0]['reason'], $line[0]['user_id']]);
        $whole = $this->events($order['id'], 'cancelled');
        $this->assertSame(['open', 'cancelled'], [$whole[0]['from'], $whole[0]['to']]);
        $this->assertSame(1, $whole[0]['data']['summary']['merma']);
    }

    public function test_preparing_then_cancelling_is_reported_to_the_owner_and_admin(): void
    {
        // 1. quick: the kitchen marks it preparing and the cashier cancels two minutes later
        $quick = $this->order($this->cajero);
        $this->api($this->cocina, 'PUT', 'kitchen/items/'.$quick['items'][0]['id'], ['kitchen_status' => 'preparing'])->assertOk();
        $this->travel(2)->minutes();
        $this->api($this->cajero, 'POST', "orders/{$quick['id']}/cancel", ['reason' => 'Se fueron'])->assertOk();

        // 2. same user: the admin moves it to ready and cancels it much later
        $same = $this->order($this->admin);
        $this->api($this->admin, 'PUT', 'kitchen/items/'.$same['items'][0]['id'], ['kitchen_status' => 'ready'])->assertOk();
        $this->travel(40)->minutes();
        $this->api($this->admin, 'POST', "orders/{$same['id']}/cancel", ['reason' => 'Error'])->assertOk();

        // 3. not suspicious: prepared by the kitchen long before another user cancels
        $normal = $this->order($this->cajero);
        $this->api($this->cocina, 'PUT', 'kitchen/items/'.$normal['items'][0]['id'], ['kitchen_status' => 'preparing'])->assertOk();
        $this->travel(30)->minutes();
        $this->api($this->cajero, 'POST', "orders/{$normal['id']}/cancel", ['reason' => 'Tardó mucho'])->assertOk();

        // 4. not suspicious: cancelled before preparing (it goes back to the inventory)
        $early = $this->order($this->cajero);
        $this->api($this->cajero, 'POST', "orders/{$early['id']}/cancel", ['reason' => 'Se arrepintió'])->assertOk();

        $report = $this->api($this->admin, 'GET', 'audit/suspicious')->assertOk()->json();
        $this->assertSame(2, $report['total']);
        $users = collect($report['users'])->keyBy('user_id');
        $this->assertSame([1, 0], [$users[$this->cajero->id]['count'], $users[$this->cajero->id]['same_user']]);
        $this->assertSame([1, 1], [$users[$this->admin->id]['count'], $users[$this->admin->id]['same_user']]);
        $case = $users[$this->cajero->id]['cases'][0];
        $this->assertSame([$quick['code'], 'Cocina', 'Cajero', 'preparing'], [$case['order_code'], $case['moved_by_name'], $case['cancelled_by_name'], $case['state']]);
        $this->assertEqualsWithDelta(2, $case['minutes'], 0.1);

        // only the last 30 days count, and workers cannot see it
        $this->travel(31)->days();
        $this->assertSame(0, $this->api($this->owner, 'GET', 'audit/suspicious')->assertOk()->json('total'));
        $this->api($this->cajero, 'GET', 'audit/suspicious')->assertForbidden();
        $this->api($this->cocina, 'GET', 'audit/suspicious')->assertForbidden();
    }

    public function test_cancellation_locks_the_order_again_and_refuses_an_order_closed_meanwhile(): void
    {
        $data = $this->order($this->cajero);
        app(TenantManager::class)->connect($this->biz->fresh());
        $stale = Order::findOrFail($data['id']);            // read before another request closes it
        Order::whereKey($data['id'])->update(['status' => 'paid']);

        try {
            app(OrderCancellation::class)->cancel($stale, $this->cajero, $this->biz, 'Tarde', null, false, false);
            $this->fail('A closed order must not be cancelled.');
        } catch (HttpException $e) {
            $this->assertSame(422, $e->getStatusCode());
        }
        $this->assertSame('paid', Order::whereKey($data['id'])->value('status'));
        $this->assertSame(0, OrderEvent::where('type', 'cancelled')->count());
    }
}
