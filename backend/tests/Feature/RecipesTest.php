<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\Tenant\StaffDebt;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Phase 3: recipes, ingredients, variations, preparation clock and the cancellation rules of prepared items. */
class RecipesTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    private User $owner;

    private User $cajero;

    private User $cocina;

    private User $admin;

    private Business $biz;

    private array $dish;       // prepared product (goes to the kitchen)

    private array $flour;      // ingredient, 1000 g

    private array $milk;       // ingredient, 1000 ml

    private array $oatMilk;    // ingredient, 1000 ml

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

        foreach (['cajero' => 'cajero', 'cocina' => 'cocina', 'admin' => 'admin'] as $prop => $role) {
            $this->{$prop} = User::factory()->create();
            $this->biz->users()->attach($this->{$prop}->id, ['role' => $role]);
        }

        $this->dish = collect($this->api($this->owner, 'GET', 'products')->json())->first(fn ($p) => $p['send_to_kitchen']);
        $this->flour = $this->ingredient('Harina', 'g', 0.01, 1000);
        $this->milk = $this->ingredient('Leche', 'ml', 0.002, 1000);
        $this->oatMilk = $this->ingredient('Leche de avena', 'ml', 0.004, 1000);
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

    private function ingredient(string $name, string $unit, float $cost, float $stock): array
    {
        return $this->api($this->owner, 'POST', 'products', ['name' => $name, 'price' => 0, 'cost' => $cost, 'stock' => $stock,
            'is_ingredient' => true, 'unit' => $unit])->assertCreated()->json();
    }

    private function stock(int $id): float
    {
        return (float) collect($this->api($this->owner, 'GET', 'products')->json())->firstWhere('id', $id)['stock'];
    }

    /** Default recipe: 100 g flour + 200 ml milk per dish, 10 minutes. Variation: oat milk instead. */
    private function recipes(): array
    {
        $base = $this->api($this->admin, 'POST', 'recipes', ['product_id' => $this->dish['id'], 'prep_minutes' => 10, 'items' => [
            ['ingredient_id' => $this->flour['id'], 'quantity' => 100], ['ingredient_id' => $this->milk['id'], 'quantity' => 200]]])->assertCreated()->json();
        $var = $this->api($this->admin, 'POST', 'recipes', ['product_id' => $this->dish['id'], 'name' => 'Con avena', 'items' => [
            ['ingredient_id' => $this->flour['id'], 'quantity' => 100], ['ingredient_id' => $this->oatMilk['id'], 'quantity' => 200]]])->assertCreated()->json();

        return [$base, $var];
    }

    private function order(User $u, array $items, bool $fire = true): array
    {
        return $this->api($u, 'POST', 'orders', ['type' => 'counter', 'items' => $items, 'fire' => $fire])->assertCreated()->json();
    }

    private function kitchenItem(int $itemId): ?array
    {
        foreach ($this->api($this->cocina, 'GET', 'kitchen')->json() as $t) {
            foreach ($t['items'] as $i) {
                if ($i['id'] === $itemId) {
                    return $i;
                }
            }
        }

        return null;
    }

    public function test_ingredients_have_units_are_hidden_from_sales_and_never_prepared(): void
    {
        $this->assertSame('g', $this->flour['unit']);
        $this->assertTrue($this->flour['track_stock']);
        $this->assertFalse($this->flour['send_to_kitchen']);

        $sellable = collect($this->api($this->cajero, 'GET', 'products?active_only=1')->json())->pluck('id');
        $this->assertFalse($sellable->contains($this->flour['id']));
        $this->assertTrue($sellable->contains($this->dish['id']));
        // the demo data brings its own sample inputs too
        $this->assertEmpty(array_diff(['Harina', 'Leche', 'Leche de avena'], collect($this->api($this->owner, 'GET', 'products?kind=ingredient')->json())->pluck('name')->all()));

        $this->api($this->owner, 'POST', 'products', ['name' => 'X', 'price' => 0, 'is_ingredient' => true, 'unit' => 'parsec'])->assertUnprocessable();
    }

    public function test_recipe_rules_default_variation_cost_and_permissions(): void
    {
        [$base, $var] = $this->recipes();
        $this->assertTrue($base['is_default']);
        $this->assertFalse($var['is_default']);
        $this->assertEqualsWithDelta(100 * 0.01 + 200 * 0.002, $base['cost'], 0.0001);
        $this->assertSame(10, $base['prep_minutes']);

        // only inputs, no repeats, owner/admin only
        $this->api($this->admin, 'POST', 'recipes', ['product_id' => $this->dish['id'], 'items' => [['ingredient_id' => $this->dish['id'], 'quantity' => 1]]])->assertUnprocessable();
        $this->api($this->admin, 'POST', 'recipes', ['product_id' => $this->dish['id'], 'items' => [
            ['ingredient_id' => $this->flour['id'], 'quantity' => 1], ['ingredient_id' => $this->flour['id'], 'quantity' => 2]]])->assertUnprocessable();
        $this->api($this->admin, 'POST', 'recipes', ['product_id' => $this->flour['id'], 'items' => [['ingredient_id' => $this->milk['id'], 'quantity' => 1]]])->assertUnprocessable();
        $this->api($this->cocina, 'POST', 'recipes', ['product_id' => $this->dish['id'], 'items' => [['ingredient_id' => $this->milk['id'], 'quantity' => 1]]])->assertForbidden();

        // promoting the variation demotes the base; deleting the default promotes another one
        $this->api($this->admin, 'PUT', "recipes/{$var['id']}", ['is_default' => true])->assertOk();
        $list = collect($this->api($this->admin, 'GET', 'recipes?product_id='.$this->dish['id'])->json());
        $this->assertSame([$var['id']], $list->where('is_default', true)->pluck('id')->all());
        $this->api($this->admin, 'DELETE', "recipes/{$var['id']}")->assertNoContent();
        $this->assertTrue(collect($this->api($this->admin, 'GET', 'recipes')->json())->firstWhere('id', $base['id'])['is_default']);
    }

    public function test_marcha_consumes_the_ingredients_and_the_kitchen_sees_the_options(): void
    {
        [$base, $var] = $this->recipes();
        $order = $this->order($this->cajero, [['product_id' => $this->dish['id'], 'quantity' => 2]]);

        $this->assertSame(800.0, $this->stock($this->flour['id']));  // 2 × 100
        $this->assertSame(600.0, $this->stock($this->milk['id']));   // 2 × 200
        $this->assertSame(1000.0, $this->stock($this->oatMilk['id']));

        $item = $this->kitchenItem($order['items'][0]['id']);
        $this->assertSame($base['id'], $item['recipe_id']);
        $this->assertSame(10, $item['prep_minutes']);
        $this->assertCount(2, $item['recipe_options']);
        $this->assertCount(2, $item['consumed']);
        $this->assertSame(400.0, (float) collect($item['recipe_options'][0]['lines'])->firstWhere('name', 'Leche')['needed']);

        $moves = $this->api($this->admin, 'GET', 'inventory/movements')->json();
        $this->assertTrue(collect($moves)->contains(fn ($m) => $m['type'] === 'production' && $m['quantity'] == -200));
    }

    public function test_a_direct_sale_consumes_ingredients_once_at_payment(): void
    {
        $this->recipes();
        $this->api($this->cajero, 'POST', 'cash/open', ['opening_amount' => 0])->assertCreated();
        $this->api($this->cajero, 'POST', 'orders', ['type' => 'counter', 'items' => [['product_id' => $this->dish['id'], 'quantity' => 1]],
            'pay' => ['payment_method' => 'cash', 'amount_received' => 999]])->assertCreated();
        $this->assertSame(900.0, $this->stock($this->flour['id']));
        $this->assertSame(800.0, $this->stock($this->milk['id']));
    }

    public function test_preparation_clock_starts_when_preparing_and_the_item_waits_for_the_preparer(): void
    {
        $this->recipes();
        $order = $this->order($this->cajero, [['product_id' => $this->dish['id'], 'quantity' => 1]]);
        $id = $order['items'][0]['id'];

        $this->assertNull($this->kitchenItem($id)['prep_started_at']);
        $this->api($this->cocina, 'PUT', "kitchen/items/{$id}", ['kitchen_status' => 'preparing'])->assertOk();
        $started = $this->kitchenItem($id)['prep_started_at'];
        $this->assertNotNull($started);

        // moving on does not reset it; going back does
        $this->api($this->cocina, 'PUT', "kitchen/items/{$id}", ['kitchen_status' => 'preparing'])->assertOk();
        $this->assertSame($started, $this->kitchenItem($id)['prep_started_at']);
        // a line never goes back for workers (that would turn merma / a charge into a free restore); an admin may roll it back
        $this->api($this->cocina, 'PUT', "kitchen/items/{$id}", ['kitchen_status' => 'pending'])->assertForbidden();
        $this->api($this->admin, 'PUT', "kitchen/items/{$id}", ['kitchen_status' => 'pending'])->assertOk();
        $this->assertNull($this->kitchenItem($id)['prep_started_at']);
    }

    public function test_a_delivered_line_cannot_be_rolled_back_to_dodge_the_charge(): void
    {
        $this->recipes();
        $order = $this->order($this->cajero, [['product_id' => $this->dish['id'], 'quantity' => 1]]);
        $id = $order['items'][0]['id'];
        $this->api($this->cocina, 'PUT', "kitchen/items/{$id}", ['kitchen_status' => 'served'])->assertOk();

        foreach ([$this->cocina, $this->cajero] as $u) {
            $this->api($u, 'PUT', "kitchen/items/{$id}", ['kitchen_status' => 'pending'])->assertForbidden();
            $this->api($u, 'PUT', "kitchen/items/{$id}", ['kitchen_status' => 'preparing'])->assertForbidden();
        }
        $res = $this->api($this->cajero, 'POST', "orders/{$order['id']}/cancel", ['reason' => 'Se fueron'])->assertOk();
        $this->assertSame(1, $res->json('summary.charged'));
        $this->assertNotNull($res->json('debt'));
    }

    public function test_ingredients_cannot_be_sold_and_their_unit_is_locked_once_used(): void
    {
        $this->recipes();
        $this->api($this->cajero, 'POST', 'orders', ['type' => 'counter', 'items' => [['product_id' => $this->flour['id'], 'quantity' => 1]]])->assertUnprocessable();
        // once used, the unit only changes within its family (kg ↔ g converts; g → ml is blocked)
        $this->api($this->admin, 'PUT', "products/{$this->flour['id']}", ['name' => 'Harina', 'price' => 0, 'is_ingredient' => true, 'unit' => 'ml'])->assertUnprocessable();
        $this->api($this->admin, 'PUT', "products/{$this->oatMilk['id']}", ['name' => 'Leche de avena', 'price' => 0, 'is_ingredient' => true, 'unit' => 'kg'])->assertUnprocessable(); // used by a variation
        $free = $this->ingredient('Sal', 'g', 0.001, 100);
        $this->api($this->admin, 'PUT', "products/{$free['id']}", ['name' => 'Sal', 'price' => 0, 'is_ingredient' => true, 'unit' => 'kg'])->assertOk()->assertJsonPath('unit', 'kg');
    }

    public function test_only_the_preparer_or_an_admin_can_swap_the_recipe(): void
    {
        [$base, $var] = $this->recipes();
        $order = $this->order($this->cajero, [['product_id' => $this->dish['id'], 'quantity' => 1]]);
        $id = $order['items'][0]['id'];
        $this->api($this->cajero, 'PUT', "kitchen/items/{$id}/recipe", ['recipe_id' => $var['id']])->assertForbidden();
        $this->api($this->cocina, 'PUT', "kitchen/items/{$id}/recipe", ['recipe_id' => $var['id'], 'reason' => 'Sin leche'])->assertOk();
    }

    public function test_waiving_a_served_recipe_dish_writes_off_the_ingredients_at_cost(): void
    {
        $this->recipes();
        $order = $this->order($this->cajero, [['product_id' => $this->dish['id'], 'quantity' => 1]]);
        $this->api($this->cocina, 'PUT', 'kitchen/items/'.$order['items'][0]['id'], ['kitchen_status' => 'served'])->assertOk();

        $this->api($this->admin, 'POST', "orders/{$order['id']}/cancel", ['reason' => 'Cortesía de la casa', 'waive' => true])->assertOk()->assertJsonPath('debt', null);
        $waste = $this->api($this->admin, 'GET', 'inventory/waste')->json();
        $this->assertSame(['Harina', 'Leche'], collect($waste['items'])->pluck('name')->sort()->values()->all());
        $this->assertEqualsWithDelta(100 * 0.01 + 200 * 0.002, $waste['total_cost'], 0.001);
    }

    public function test_the_preparer_can_swap_to_a_variation_until_it_is_ready(): void
    {
        [$base, $var] = $this->recipes();
        $order = $this->order($this->cajero, [['product_id' => $this->dish['id'], 'quantity' => 2]]);
        $id = $order['items'][0]['id'];
        $this->assertSame(600.0, $this->stock($this->milk['id']));

        $this->api($this->cocina, 'PUT', "kitchen/items/{$id}/recipe", ['recipe_id' => $var['id'], 'reason' => 'Sin leche'])->assertOk()->assertJsonPath('recipe_id', $var['id']);
        $this->assertSame(1000.0, $this->stock($this->milk['id']), 'milk goes back');
        $this->assertSame(600.0, $this->stock($this->oatMilk['id']), 'oat milk is used instead');
        $this->assertSame(800.0, $this->stock($this->flour['id']), 'flour is not counted twice');
        $this->assertSame(['Harina', 'Leche de avena'], collect($this->kitchenItem($id)['consumed'])->pluck('name')->sort()->values()->all());

        // same recipe again is a no-op; a recipe of another product is refused
        $this->api($this->cocina, 'PUT', "kitchen/items/{$id}/recipe", ['recipe_id' => $var['id'], 'reason' => 'Sin leche'])->assertOk();
        $this->assertSame(600.0, $this->stock($this->oatMilk['id']));
        $other = collect($this->api($this->owner, 'GET', 'products')->json())->first(fn ($p) => $p['send_to_kitchen'] && $p['id'] !== $this->dish['id']);
        $foreign = $this->api($this->admin, 'POST', 'recipes', ['product_id' => $other['id'], 'items' => [['ingredient_id' => $this->milk['id'], 'quantity' => 5]]])->json();
        $this->api($this->cocina, 'PUT', "kitchen/items/{$id}/recipe", ['recipe_id' => $foreign['id'], 'reason' => 'x'])->assertUnprocessable();

        // once it is ready it cannot change any more
        $this->api($this->cocina, 'PUT', "kitchen/items/{$id}", ['kitchen_status' => 'ready'])->assertOk();
        $this->api($this->cocina, 'PUT', "kitchen/items/{$id}/recipe", ['recipe_id' => $base['id'], 'reason' => 'x'])->assertNotFound();
    }

    public function test_cancelling_before_preparing_gives_the_ingredients_back_and_charges_nobody(): void
    {
        $this->recipes();
        $order = $this->order($this->cajero, [['product_id' => $this->dish['id'], 'quantity' => 2]]);

        $res = $this->api($this->cajero, 'POST', "orders/{$order['id']}/cancel", ['reason' => 'El cliente se arrepintió'])->assertOk();
        $this->assertNull($res->json('debt'));
        $this->assertSame(['released' => 1, 'merma' => 0, 'charged' => 0], $res->json('summary'));
        $this->assertSame(1000.0, $this->stock($this->flour['id']));
        $this->assertSame(1000.0, $this->stock($this->milk['id']));
        $this->assertSame(0, StaffDebt::withoutGlobalScopes()->count());
        $this->assertCount(0, $this->api($this->admin, 'GET', 'inventory/waste')->json('items'));
    }

    public function test_cancelling_while_preparing_or_ready_is_merma_without_charge(): void
    {
        $this->recipes();
        foreach (['preparing', 'ready'] as $state) {
            $order = $this->order($this->cajero, [['product_id' => $this->dish['id'], 'quantity' => 1]]);
            $id = $order['items'][0]['id'];
            $this->api($this->cocina, 'PUT', "kitchen/items/{$id}", ['kitchen_status' => $state])->assertOk();
            $res = $this->api($this->cajero, 'POST', "orders/{$order['id']}/cancel", ['reason' => 'Error del cliente'])->assertOk();
            $this->assertNull($res->json('debt'), $state);
            $this->assertSame(1, $res->json('summary.merma'));
        }

        // twice 100 g + 200 ml stay consumed (not deducted again) and are listed as merma of the ingredients
        $this->assertSame(800.0, $this->stock($this->flour['id']));
        $this->assertSame(600.0, $this->stock($this->milk['id']));
        $waste = $this->api($this->admin, 'GET', 'inventory/waste')->json();
        $this->assertCount(4, $waste['items']);
        $this->assertSame(['prep'], array_values(array_unique(array_column($waste['items'], 'source'))));
        $this->assertSame([false], array_values(array_unique(array_column($waste['items'], 'stock_adjusted'))));
        $this->assertEqualsWithDelta(2 * (100 * 0.01 + 200 * 0.002), $waste['total_cost'], 0.001);
        $this->assertSame(0, StaffDebt::withoutGlobalScopes()->count());
    }

    public function test_cancelling_after_it_was_served_charges_the_worker_and_mixed_orders_are_split(): void
    {
        $this->recipes();
        $shelf = collect($this->api($this->owner, 'GET', 'products')->json())->first(fn ($p) => $p['track_stock'] && ! $p['send_to_kitchen'] && ! $p['is_ingredient']);

        // delivered dish + a bottle from the shelf + a dish not started yet
        $order = $this->order($this->cajero, [['product_id' => $this->dish['id'], 'quantity' => 1], ['product_id' => $shelf['id'], 'quantity' => 1]]);
        $dishLine = collect($order['items'])->firstWhere('product_id', $this->dish['id']);
        $this->api($this->cocina, 'PUT', "kitchen/items/{$dishLine['id']}", ['kitchen_status' => 'served'])->assertOk();
        $this->api($this->cajero, 'POST', "orders/{$order['id']}/items", ['items' => [['product_id' => $this->dish['id'], 'quantity' => 1, 'notes' => 'otro']], 'fire' => true])->assertOk();

        $res = $this->api($this->cajero, 'POST', "orders/{$order['id']}/cancel", ['reason' => 'Se fueron sin pagar'])->assertOk();
        $this->assertSame(['released' => 1, 'merma' => 0, 'charged' => 2], $res->json('summary'));
        $this->assertEqualsWithDelta($this->dish['price'] + $shelf['price'], $res->json('debt.amount'), 0.001);
        $this->assertSame(900.0, $this->stock($this->flour['id']), 'the delivered dish stays consumed (100), the one not started went back');
    }

    public function test_ingredient_integrity_and_counts_are_valued_at_cost(): void
    {
        [$base] = $this->recipes();

        // used by a recipe: cannot be deleted nor stop being an input; a dish with a recipe cannot become an input
        $this->api($this->admin, 'DELETE', "products/{$this->milk['id']}")->assertUnprocessable();
        $this->api($this->admin, 'PUT', "products/{$this->milk['id']}", ['name' => 'Leche', 'price' => 1, 'is_ingredient' => false])->assertUnprocessable();
        $this->api($this->admin, 'PUT', "products/{$this->dish['id']}", ['name' => $this->dish['name'], 'price' => $this->dish['price'], 'is_ingredient' => true])->assertUnprocessable();

        // a count below the system value creates a debt valued at cost (an input has no sale price)
        $this->api($this->admin, 'POST', "products/{$this->flour['id']}/stock", ['type' => 'adjust', 'quantity' => 900, 'responsible_user_id' => $this->cajero->id])->assertOk();
        $debt = $this->api($this->admin, 'GET', 'debts')->json()[0];
        $this->assertEqualsWithDelta(100 * 0.01, $debt['amount'], 0.0001);

        // deleting the dish removes its recipes, and then the inputs are free again
        $this->api($this->admin, 'DELETE', "products/{$this->dish['id']}")->assertNoContent();
        $this->assertCount(0, $this->api($this->admin, 'GET', "recipes?product_id={$this->dish['id']}")->json());
        $this->api($this->admin, 'DELETE', "products/{$this->milk['id']}")->assertNoContent();
    }
}
