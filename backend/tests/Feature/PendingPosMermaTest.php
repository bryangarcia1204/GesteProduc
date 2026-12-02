<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\Tenant\Waste;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Pending items of the POS / merma group: confirmation when marchando without enough
 * ingredients (3.4) and the merma listing with aggregated totals per reason and unit,
 * date range and order codes (2.4, 3.9).
 */
class PendingPosMermaTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    private User $owner;

    private User $cajero;

    private User $admin;

    private Business $biz;

    private array $dish;    // prepared product: 100 g of flour each

    private array $flour;   // ingredient counted in kg: 0.15 kg in stock

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/gp-tests-'.uniqid();
        File::ensureDirectoryExists($this->dir);
        config(['tenancy.sqlite_path' => $this->dir, 'tenancy.driver' => 'sqlite']);

        $this->owner = User::factory()->create();
        Sanctum::actingAs($this->owner);
        $slug = $this->postJson('/api/businesses', ['name' => 'Restaurante Pos', 'type' => 'restaurante', 'demo_data' => false])->assertCreated()->json('slug');
        $this->biz = Business::where('slug', $slug)->firstOrFail();

        foreach (['cajero' => 'cajero', 'admin' => 'admin'] as $prop => $role) {
            $this->{$prop} = User::factory()->create();
            $this->biz->users()->attach($this->{$prop}->id, ['role' => $role]);
        }

        $this->flour = $this->api($this->owner, 'POST', 'products', ['name' => 'Harina', 'price' => 0, 'cost' => 20, 'stock' => 0.15,
            'is_ingredient' => true, 'unit' => 'kg'])->assertCreated()->json();
        $this->dish = $this->api($this->owner, 'POST', 'products', ['name' => 'Crepa', 'price' => 50, 'cost' => 2,
            'send_to_kitchen' => true])->assertCreated()->json();
        // the recipe line is written in grams, the ingredient is counted in kg
        $this->api($this->admin, 'POST', 'recipes', ['product_id' => $this->dish['id'], 'items' => [
            ['ingredient_id' => $this->flour['id'], 'quantity' => 100, 'unit' => 'g']]])->assertCreated();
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

    private function stock(int $id): float
    {
        return (float) collect($this->api($this->owner, 'GET', 'products')->json())->firstWhere('id', $id)['stock'];
    }

    private function dishes(float $quantity): array
    {
        return [['product_id' => $this->dish['id'], 'quantity' => $quantity]];
    }

    // ----------------------------------------------------------------- 3.4

    public function test_marchar_without_enough_ingredients_asks_for_confirmation(): void
    {
        $res = $this->api($this->cajero, 'POST', 'orders', ['type' => 'counter', 'items' => $this->dishes(2), 'fire' => true])
            ->assertStatus(422)->assertJsonPath('code', 'insufficient_ingredients');
        $this->assertSame([[
            'ingredient_id' => $this->flour['id'], 'ingredient' => 'Harina', 'needed' => 0.2, 'available' => 0.15, 'missing' => 0.05, 'unit' => 'kg',
        ]], $res->json('shortages'));

        // nothing happened: no order, no stock taken
        $this->assertSame([], $this->api($this->owner, 'GET', 'orders')->json());
        $this->assertSame(0.15, $this->stock($this->flour['id']));

        // confirmed: it is marchado (the stock goes negative) and the owner/admin sees it in the history
        $order = $this->api($this->cajero, 'POST', 'orders', ['type' => 'counter', 'items' => $this->dishes(2), 'fire' => true, 'confirm_shortage' => true])
            ->assertCreated()->json();
        $this->assertNotNull($order['fired_at']);
        $this->assertEqualsWithDelta(-0.05, $this->stock($this->flour['id']), 0.0001);

        $events = collect($this->api($this->admin, 'GET', "orders/{$order['id']}/events")->assertOk()->json('events'));
        $shortage = $events->firstWhere('type', 'shortage');
        $this->assertNotNull($shortage);
        $this->assertSame($this->cajero->id, $shortage['user_id']);
        $this->assertSame('Harina', $shortage['data']['shortages'][0]['ingredient']);
        $this->assertLessThan($events->search(fn ($e) => $e['type'] === 'fired'), $events->search(fn ($e) => $e['type'] === 'shortage'));
    }

    public function test_enough_ingredients_marcha_without_asking(): void
    {
        $order = $this->api($this->cajero, 'POST', 'orders', ['type' => 'counter', 'items' => $this->dishes(1), 'fire' => true])->assertCreated()->json();
        $this->assertEqualsWithDelta(0.05, $this->stock($this->flour['id']), 0.0001);
        $types = collect($this->api($this->admin, 'GET', "orders/{$order['id']}/events")->json('events'))->pluck('type');
        $this->assertNotContains('shortage', $types->all());
    }

    public function test_the_fire_and_add_items_paths_also_ask(): void
    {
        // saving without marchar never asks
        $order = $this->api($this->cajero, 'POST', 'orders', ['type' => 'counter', 'items' => $this->dishes(1), 'fire' => false])->assertCreated()->json();
        $this->api($this->cajero, 'POST', "orders/{$order['id']}/items", ['items' => $this->dishes(1)])->assertOk();

        $this->api($this->cajero, 'POST', "orders/{$order['id']}/fire")->assertStatus(422)->assertJsonPath('code', 'insufficient_ingredients')
            ->assertJsonPath('shortages.0.needed', 0.2);
        $this->assertSame(0.15, $this->stock($this->flour['id']));
        $this->assertNull($this->api($this->cajero, 'GET', "orders/{$order['id']}")->json('fired_at'));

        $this->api($this->cajero, 'POST', "orders/{$order['id']}/fire", ['confirm_shortage' => true])->assertOk();
        $this->assertEqualsWithDelta(-0.05, $this->stock($this->flour['id']), 0.0001);

        // a later round: the stock is already negative, so it asks again
        $this->api($this->cajero, 'POST', "orders/{$order['id']}/items", ['items' => [['product_id' => $this->dish['id'], 'quantity' => 1, 'notes' => 'otra']], 'fire' => true])
            ->assertStatus(422)->assertJsonPath('shortages.0.available', -0.05)->assertJsonPath('shortages.0.missing', 0.1);
        $this->api($this->cajero, 'POST', "orders/{$order['id']}/items", ['items' => [['product_id' => $this->dish['id'], 'quantity' => 1, 'notes' => 'otra']], 'fire' => true, 'confirm_shortage' => true])
            ->assertOk();
        $this->assertEqualsWithDelta(-0.15, $this->stock($this->flour['id']), 0.0001);
    }

    public function test_a_direct_sale_charged_at_once_also_asks(): void
    {
        $this->api($this->cajero, 'POST', 'cash/open', ['opening_amount' => 0])->assertCreated();
        $pay = ['payment_method' => 'cash', 'amount_received' => 100];

        $this->api($this->cajero, 'POST', 'orders', ['type' => 'counter', 'items' => $this->dishes(2), 'pay' => $pay])
            ->assertStatus(422)->assertJsonPath('code', 'insufficient_ingredients');
        $this->assertSame([], $this->api($this->owner, 'GET', 'orders')->json());

        $sale = $this->api($this->cajero, 'POST', 'orders', ['type' => 'counter', 'items' => $this->dishes(2), 'pay' => $pay, 'confirm_shortage' => true])
            ->assertCreated()->assertJsonPath('status', 'paid')->json();
        $this->assertEqualsWithDelta(-0.05, $this->stock($this->flour['id']), 0.0001);
        $this->assertContains('shortage', collect($this->api($this->admin, 'GET', "orders/{$sale['id']}/events")->json('events'))->pluck('type')->all());

        // paying an order already marchado does not ask again (its ingredients already left)
        $order = $this->api($this->cajero, 'POST', 'orders', ['type' => 'counter', 'items' => $this->dishes(1), 'fire' => true, 'confirm_shortage' => true])->assertCreated()->json();
        $this->api($this->cajero, 'POST', "orders/{$order['id']}/pay", $pay)->assertOk()->assertJsonPath('status', 'paid');
    }

    // ------------------------------------------------------------ 2.4 / 3.9

    public function test_merma_totals_cover_the_whole_range_grouped_by_reason_and_unit(): void
    {
        $shelf = $this->api($this->owner, 'POST', 'products', ['name' => 'Refresco', 'price' => 20, 'cost' => 8, 'stock' => 50, 'track_stock' => true])
            ->assertCreated()->json();
        foreach ([1, 2, 3] as $q) {
            $this->api($this->admin, 'POST', "products/{$shelf['id']}/waste", ['quantity' => $q, 'reason' => 'breakage'])->assertCreated();
        }
        $this->api($this->admin, 'POST', "products/{$this->flour['id']}/waste", ['quantity' => 0.05, 'reason' => 'breakage'])->assertCreated();
        $this->api($this->admin, 'POST', "products/{$this->flour['id']}/waste", ['quantity' => 0.02, 'reason' => 'expired'])->assertCreated();

        $res = $this->api($this->admin, 'GET', 'inventory/waste?per_page=2')->assertOk()->json();
        $this->assertSame(now()->startOfMonth()->toDateString(), $res['from']);
        $this->assertSame(now()->toDateString(), $res['to']);
        $this->assertSame(5, $res['count']);
        $this->assertCount(2, $res['items']);
        $this->assertSame(3, $res['last_page']);
        // the totals do not depend on the page
        $this->assertEqualsWithDelta(6 * 8 + 0.07 * 20, $res['total_cost'], 0.001);

        $breakage = $res['by_reason']['breakage'];
        $this->assertSame(4, $breakage['count']);
        $this->assertEqualsWithDelta(48 + 1.0, $breakage['cost'], 0.001);
        $units = collect($breakage['units'])->keyBy('unit');
        $this->assertEqualsWithDelta(6, $units['u']['quantity'], 0.0001);
        $this->assertEqualsWithDelta(0.05, $units['kg']['quantity'], 0.0001);
        $this->assertSame(['kg'], array_column($res['by_reason']['expired']['units'], 'unit'));
        $this->assertEqualsWithDelta(0.02, $res['by_reason']['expired']['units'][0]['quantity'], 0.0001);

        // the rows carry the unit of their product; the newest first
        $this->assertSame('kg', $res['items'][0]['unit']);
        $this->assertSame('expired', $res['items'][0]['reason']);
        $page3 = $this->api($this->admin, 'GET', 'inventory/waste?per_page=2&page=3')->json();
        $this->assertCount(1, $page3['items']);
        $this->assertSame('u', $page3['items'][0]['unit']);
    }

    public function test_merma_date_range_filter(): void
    {
        $shelf = $this->api($this->owner, 'POST', 'products', ['name' => 'Refresco', 'price' => 20, 'cost' => 8, 'stock' => 50, 'track_stock' => true])
            ->assertCreated()->json();
        $old = $this->api($this->admin, 'POST', "products/{$shelf['id']}/waste", ['quantity' => 4, 'reason' => 'expired'])->assertCreated()->json();
        $this->api($this->admin, 'POST', "products/{$shelf['id']}/waste", ['quantity' => 1, 'reason' => 'breakage'])->assertCreated();
        $past = now()->subMonths(2)->startOfMonth()->addDays(3);
        Waste::withoutGlobalScopes()->whereKey($old['id'])->update(['created_at' => $past]);

        // default: the current month only
        $res = $this->api($this->admin, 'GET', 'inventory/waste')->json();
        $this->assertSame(1, $res['count']);
        $this->assertSame(['breakage'], array_keys($res['by_reason']));

        $res = $this->api($this->admin, 'GET', 'inventory/waste?from='.$past->copy()->subDay()->toDateString().'&to='.$past->toDateString())->json();
        $this->assertSame(1, $res['count']);
        $this->assertEqualsWithDelta(32, $res['total_cost'], 0.001);
        $this->assertSame($old['id'], $res['items'][0]['id']);

        $res = $this->api($this->admin, 'GET', 'inventory/waste?from='.$past->toDateString().'&to='.now()->toDateString())->json();
        $this->assertSame(2, $res['count']);
        $this->assertEqualsWithDelta(40, $res['total_cost'], 0.001);

        $this->api($this->admin, 'GET', 'inventory/waste?from=no-es-fecha')->assertStatus(422);
    }

    public function test_merma_of_a_cancelled_order_shows_the_order_code(): void
    {
        $shelf = $this->api($this->owner, 'POST', 'products', ['name' => 'Refresco', 'price' => 20, 'cost' => 8, 'stock' => 50, 'track_stock' => true])
            ->assertCreated()->json();
        // a few orders first, so the code and the internal id differ
        foreach ([1, 2] as $i) {
            $o = $this->api($this->cajero, 'POST', 'orders', ['type' => 'counter', 'items' => [['product_id' => $shelf['id'], 'quantity' => 1]]])->assertCreated()->json();
            $this->api($this->cajero, 'POST', "orders/{$o['id']}/cancel", [])->assertOk();
        }
        $order = $this->api($this->cajero, 'POST', 'orders', ['type' => 'counter', 'items' => [['product_id' => $shelf['id'], 'quantity' => 1]], 'fire' => true])
            ->assertCreated()->json();
        $this->api($this->admin, 'POST', "orders/{$order['id']}/cancel", ['reason' => 'Se cayó', 'waive' => true])->assertOk();

        $row = $this->api($this->admin, 'GET', 'inventory/waste')->json('items.0');
        $this->assertSame($order['id'], $row['order_id']);
        $this->assertSame($order['code'], $row['order_code']);
        $this->assertSame('00003', $row['order_code']);
    }

    public function test_merma_listing_is_isolated_per_business_and_admin_only(): void
    {
        $shelf = $this->api($this->owner, 'POST', 'products', ['name' => 'Refresco', 'price' => 20, 'cost' => 8, 'stock' => 50, 'track_stock' => true])
            ->assertCreated()->json();
        $this->api($this->admin, 'POST', "products/{$shelf['id']}/waste", ['quantity' => 1, 'reason' => 'breakage'])->assertCreated();

        // another business of the same owner lives in the same database: its merma must not leak in
        Sanctum::actingAs($this->owner);
        $other = $this->postJson('/api/businesses', ['name' => 'Bar Pos', 'type' => 'bar', 'demo_data' => false])->assertCreated()->json('slug');
        $p2 = $this->postJson("/api/b/{$other}/products", ['name' => 'Cerveza', 'price' => 30, 'cost' => 12, 'stock' => 10, 'track_stock' => true, 'unit' => 'l'])
            ->assertCreated()->json();
        $this->postJson("/api/b/{$other}/products/{$p2['id']}/waste", ['quantity' => 2, 'reason' => 'breakage'])->assertCreated();

        $res = $this->api($this->admin, 'GET', 'inventory/waste')->assertOk()->json();
        $this->assertSame(1, $res['count']);
        $this->assertEqualsWithDelta(8, $res['total_cost'], 0.001);
        $this->assertSame(['u'], array_column($res['by_reason']['breakage']['units'], 'unit'));

        Sanctum::actingAs($this->owner);
        $this->assertSame(1, $this->getJson("/api/b/{$other}/inventory/waste")->assertOk()->json('count'));

        // workers do not see the merma (costs)
        $this->api($this->cajero, 'GET', 'inventory/waste')->assertForbidden();
    }
}
