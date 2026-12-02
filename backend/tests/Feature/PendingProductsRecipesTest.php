<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Pending items 3.2, 3.3, 3.5 and 3.7: costs hidden from the workers, product cost linked to its
 * recipe, unit conversion in recipes and ingredients, and demo ingredients / recipes.
 */
class PendingProductsRecipesTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    private User $owner;

    private User $admin;

    private User $cajero;

    private User $mesero;

    private User $cocina;

    private Business $biz;

    private array $dish;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/gp-tests-'.uniqid();
        File::ensureDirectoryExists($this->dir);
        config(['tenancy.sqlite_path' => $this->dir, 'tenancy.driver' => 'sqlite']);

        $this->owner = User::factory()->create();
        $this->biz = $this->business('restaurante');
        foreach (['admin' => 'admin', 'cajero' => 'cajero', 'mesero' => 'mesero', 'cocina' => 'cocina'] as $prop => $role) {
            $this->{$prop} = User::factory()->create();
            $this->biz->users()->attach($this->{$prop}->id, ['role' => $role]);
        }
        // a prepared demo product without a demo recipe
        $this->dish = collect($this->api($this->owner, 'GET', 'products')->json())->first(fn ($p) => $p['send_to_kitchen'] && $p['recipe_cost'] === null);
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
        $slug = $this->postJson('/api/businesses', ['name' => ucfirst($type).' '.uniqid(), 'type' => $type, 'demo_data' => true])->assertCreated()->json('slug');

        return Business::where('slug', $slug)->firstOrFail();
    }

    private function api(User $u, string $method, string $path, array $body = [], ?Business $b = null)
    {
        Sanctum::actingAs($u);

        return $this->json($method, '/api/b/'.($b ?? $this->biz)->slug.'/'.$path, $body);
    }

    private function product(int $id, ?Business $b = null): array
    {
        return collect($this->api($this->owner, 'GET', 'products', [], $b)->json())->firstWhere('id', $id);
    }

    private function ingredient(string $name, string $unit, float $cost, float $stock, float $min = 0): array
    {
        return $this->api($this->owner, 'POST', 'products', ['name' => $name, 'price' => 0, 'cost' => $cost, 'stock' => $stock,
            'min_stock' => $min, 'is_ingredient' => true, 'unit' => $unit])->assertCreated()->json();
    }

    private function fire(User $u, int $productId, int $qty = 1, ?Business $b = null): array
    {
        return $this->api($u, 'POST', 'orders', ['type' => 'counter', 'items' => [['product_id' => $productId, 'quantity' => $qty]], 'fire' => true], $b)
            ->assertCreated()->json();
    }

    public function test_costs_are_hidden_from_every_role_but_owner_and_admin(): void
    {
        foreach ([$this->cajero, $this->mesero, $this->cocina] as $worker) {
            $rows = $this->api($worker, 'GET', 'products')->assertOk()->json();
            $this->assertNotEmpty($rows);
            foreach ($rows as $row) {
                $this->assertArrayNotHasKey('cost', $row);
                $this->assertArrayNotHasKey('recipe_cost', $row);
                $this->assertArrayNotHasKey('cost_from_recipe', $row);
            }
            $this->api($worker, 'GET', 'recipes')->assertForbidden();
            $this->api($worker, 'POST', "products/{$this->dish['id']}/recipe-cost")->assertForbidden();
        }

        foreach ([$this->owner, $this->admin] as $boss) {
            $row = collect($this->api($boss, 'GET', 'products')->json())->firstWhere('id', $this->dish['id']);
            $this->assertArrayHasKey('cost', $row);
            $this->assertArrayHasKey('recipe_cost', $row);
        }
    }

    public function test_recipe_lines_use_compatible_units_and_convert_when_consumed_and_costed(): void
    {
        $flour = $this->ingredient('Harina fina', 'kg', 2.0, 10);
        $egg = $this->ingredient('Huevo', 'u', 0.15, 30);

        // grams of an ingredient counted in kg are fine; millilitres are not
        $this->api($this->admin, 'POST', 'recipes', ['product_id' => $this->dish['id'], 'items' => [
            ['ingredient_id' => $flour['id'], 'quantity' => 250, 'unit' => 'ml']]])->assertUnprocessable();
        $recipe = $this->api($this->admin, 'POST', 'recipes', ['product_id' => $this->dish['id'], 'items' => [
            ['ingredient_id' => $flour['id'], 'quantity' => 250, 'unit' => 'g'], ['ingredient_id' => $egg['id'], 'quantity' => 2]]])->assertCreated()->json();

        $this->assertSame('g', $recipe['items'][0]['unit']);
        $this->assertSame('kg', $recipe['items'][0]['ingredient_unit']);
        $this->assertEqualsWithDelta(0.25, $recipe['items'][0]['base_quantity'], 0.000001);
        $this->assertSame('u', $recipe['items'][1]['unit']); // no unit = the ingredient's
        $this->assertEqualsWithDelta(0.25 * 2.0 + 2 * 0.15, $recipe['cost'], 0.0001);

        $order = $this->fire($this->cajero, $this->dish['id'], 2);
        $this->assertEqualsWithDelta(9.5, $this->product($flour['id'])['stock'], 0.0001);
        $this->assertEqualsWithDelta(26, $this->product($egg['id'])['stock'], 0.0001);

        $line = collect($this->api($this->cocina, 'GET', 'kitchen')->json())->pluck('items')->flatten(1)->firstWhere('order_id', $order['id']);
        $needed = collect($line['recipe_options'][0]['lines'])->firstWhere('ingredient_id', $flour['id']);
        $this->assertSame('kg', $needed['unit']);
        $this->assertEqualsWithDelta(0.5, $needed['needed'], 0.0001);

        // cancelled before preparing: the ingredients go back
        $this->api($this->cajero, 'POST', "orders/{$order['id']}/cancel", ['reason' => 'Se arrepintió'])->assertOk();
        $this->assertEqualsWithDelta(10, $this->product($flour['id'])['stock'], 0.0001);
    }

    public function test_an_ingredient_changes_unit_within_its_family_converting_stock_cost_and_recipes(): void
    {
        $milk = $this->ingredient('Leche entera', 'l', 1.2, 20, 5);
        $this->api($this->admin, 'POST', 'recipes', ['product_id' => $this->dish['id'], 'items' => [
            ['ingredient_id' => $milk['id'], 'quantity' => 200, 'unit' => 'ml']]])->assertCreated();
        $before = $this->api($this->admin, 'GET', "recipes?product_id={$this->dish['id']}")->json()[0]['cost'];
        $this->assertEqualsWithDelta(0.24, $before, 0.0001);

        // marchado while it was counted in litres, cancelled after the change
        $order = $this->fire($this->cajero, $this->dish['id']);
        $this->assertEqualsWithDelta(19.8, $this->product($milk['id'])['stock'], 0.0001);

        $body = ['name' => 'Leche entera', 'price' => 0, 'cost' => 1.2, 'min_stock' => 5, 'is_ingredient' => true];
        $this->api($this->admin, 'PUT', "products/{$milk['id']}", $body + ['unit' => 'kg'])->assertUnprocessable(); // other family, already used
        $updated = $this->api($this->admin, 'PUT', "products/{$milk['id']}", $body + ['unit' => 'ml'])->assertOk()->json();
        $this->assertSame('ml', $updated['unit']);
        $this->assertEqualsWithDelta(19800, $updated['stock'], 0.001);
        $this->assertEqualsWithDelta(5000, $updated['min_stock'], 0.001);
        $this->assertEqualsWithDelta(0.0012, $updated['cost'], 0.00001);

        $recipe = $this->api($this->admin, 'GET', "recipes?product_id={$this->dish['id']}")->json()[0];
        $this->assertEqualsWithDelta($before, $recipe['cost'], 0.0001);
        $this->assertSame('ml', $recipe['items'][0]['unit']);
        $this->assertEqualsWithDelta(200, $recipe['items'][0]['quantity'], 0.0001);

        $this->api($this->cajero, 'POST', "orders/{$order['id']}/cancel", ['reason' => 'Error'])->assertOk();
        $this->assertEqualsWithDelta(20000, $this->product($milk['id'])['stock'], 0.001);

        $this->fire($this->cajero, $this->dish['id']);
        $this->assertEqualsWithDelta(19800, $this->product($milk['id'])['stock'], 0.001);
    }

    public function test_product_cost_can_take_and_follow_its_recipe_cost(): void
    {
        $meat = $this->ingredient('Carne molida', 'kg', 8.0, 10);
        $this->api($this->owner, 'POST', "products/{$this->dish['id']}/recipe-cost")->assertUnprocessable(); // no recipe yet
        $recipe = $this->api($this->admin, 'POST', 'recipes', ['product_id' => $this->dish['id'], 'items' => [
            ['ingredient_id' => $meat['id'], 'quantity' => 200, 'unit' => 'g']]])->assertCreated()->json();
        $this->assertEqualsWithDelta(1.6, $this->product($this->dish['id'])['recipe_cost'], 0.0001);

        // "usar este costo" once: later changes do not follow
        $this->api($this->admin, 'POST', "products/{$this->dish['id']}/recipe-cost")->assertOk()->assertJsonPath('cost_from_recipe', false);
        $this->assertEqualsWithDelta(1.6, $this->product($this->dish['id'])['cost'], 0.0001);
        $this->api($this->admin, 'PUT', "products/{$meat['id']}", ['name' => 'Carne molida', 'price' => 0, 'cost' => 10, 'is_ingredient' => true, 'unit' => 'kg'])->assertOk();
        $this->assertEqualsWithDelta(1.6, $this->product($this->dish['id'])['cost'], 0.0001);
        $this->assertEqualsWithDelta(2.0, $this->product($this->dish['id'])['recipe_cost'], 0.0001);

        // kept in sync: ingredient cost, recipe and purchases update it
        $this->api($this->admin, 'POST', "products/{$this->dish['id']}/recipe-cost", ['sync' => true])->assertOk()->assertJsonPath('cost_from_recipe', true);
        $this->assertEqualsWithDelta(2.0, $this->product($this->dish['id'])['cost'], 0.0001);
        $this->api($this->admin, 'PUT', "products/{$meat['id']}", ['name' => 'Carne molida', 'price' => 0, 'cost' => 12, 'is_ingredient' => true, 'unit' => 'kg'])->assertOk();
        $this->assertEqualsWithDelta(2.4, $this->product($this->dish['id'])['cost'], 0.0001);
        $this->api($this->admin, 'PUT', "recipes/{$recipe['id']}", ['items' => [['ingredient_id' => $meat['id'], 'quantity' => 0.3, 'unit' => 'kg']]])->assertOk();
        $this->assertEqualsWithDelta(3.6, $this->product($this->dish['id'])['cost'], 0.0001);
        $this->api($this->admin, 'POST', 'purchases', ['items' => [['product_id' => $meat['id'], 'quantity' => 5, 'cost' => 10]]])->assertCreated();
        $this->assertEqualsWithDelta(3.0, $this->product($this->dish['id'])['cost'], 0.0001);

        // a cost typed by hand is ignored while it follows the recipe
        $dish = $this->product($this->dish['id']);
        $this->api($this->admin, 'PUT', "products/{$dish['id']}", ['name' => $dish['name'], 'price' => $dish['price'], 'cost' => 99, 'send_to_kitchen' => true])->assertOk()->assertJsonPath('cost', 3);
        $this->api($this->admin, 'PUT', "products/{$dish['id']}", ['name' => $dish['name'], 'price' => $dish['price'], 'cost' => 99, 'cost_from_recipe' => false, 'send_to_kitchen' => true])->assertOk();
        $this->assertEqualsWithDelta(99, $this->product($this->dish['id'])['cost'], 0.0001);
    }

    public function test_new_kitchen_businesses_bring_sample_ingredients_and_recipes(): void
    {
        $products = collect($this->api($this->owner, 'GET', 'products')->json());
        $this->assertTrue($products->where('is_ingredient', true)->isNotEmpty());
        $chicken = $products->firstWhere('name', 'Pollo a la plancha');
        $recipes = collect($this->api($this->owner, 'GET', "recipes?product_id={$chicken['id']}")->json());
        $this->assertCount(2, $recipes); // base + a variation
        $this->assertTrue($recipes[0]['is_default']);
        $this->assertSame('Con papas', $recipes[1]['name']);
        $this->assertTrue($chicken['cost_from_recipe']);
        $this->assertEqualsWithDelta($recipes[0]['cost'], $chicken['cost'], 0.0001);
        $this->assertEqualsWithDelta($chicken['recipe_cost'], $chicken['cost'], 0.0001);

        // a bar: the mojito is made from inputs bought by the litre and measured in ml
        $bar = $this->business('bar');
        $barProducts = collect($this->api($this->owner, 'GET', 'products', [], $bar)->json());
        $mojito = $barProducts->firstWhere('name', 'Mojito');
        $rum = $barProducts->firstWhere('name', 'Ron blanco');
        $this->assertCount(2, $this->api($this->owner, 'GET', "recipes?product_id={$mojito['id']}", [], $bar)->json());
        $this->fire($this->owner, $mojito['id'], 2, $bar);
        $this->assertEqualsWithDelta($rum['stock'] - 0.1, $this->product($rum['id'], $bar)['stock'], 0.0001);

        // a business without kitchen has no inputs
        $cantina = $this->business('cantina');
        $this->assertTrue(collect($this->api($this->owner, 'GET', 'products', [], $cantina)->json())->where('is_ingredient', true)->isEmpty());

        // a cafe: the latte has its base recipe and the oat-milk variation, and its cost follows the base one
        $cafe = $this->business('cafeteria');
        $latte = collect($this->api($this->owner, 'GET', 'products', [], $cafe)->json())->firstWhere('name', 'Latte');
        $latteRecipes = collect($this->api($this->owner, 'GET', "recipes?product_id={$latte['id']}", [], $cafe)->json());
        $this->assertSame(['Receta base', 'Con leche de avena'], $latteRecipes->pluck('name')->all());
        $this->assertTrue($latte['cost_from_recipe']);
        $this->assertEqualsWithDelta(0.018 * 18 + 0.2 * 1.2, $latte['cost'], 0.0001);
    }

    public function test_the_barcode_lookup_hides_the_cost_from_workers(): void
    {
        $shop = $this->business('punto_venta');
        $cajero = User::factory()->create();
        $shop->users()->attach($cajero->id, ['role' => 'cajero']);
        $code = collect($this->api($this->owner, 'GET', 'products', [], $shop)->json())->firstWhere('barcode', '!=', null)['barcode'];

        $row = $this->api($cajero, 'GET', "products/barcode/{$code}", [], $shop)->assertOk()->json();
        $this->assertArrayNotHasKey('cost', $row);
        $this->assertArrayHasKey('cost', $this->api($this->owner, 'GET', "products/barcode/{$code}", [], $shop)->assertOk()->json());
    }

    public function test_recipe_quantities_must_fit_the_three_decimals_of_the_inventory(): void
    {
        $salt = $this->ingredient('Sal fina', 'kg', 1.0, 5);
        foreach ([0.4, 1.5] as $grams) { // 0.0004 kg would consume nothing, 0.0015 kg would consume 0.002
            $this->api($this->admin, 'POST', 'recipes', ['product_id' => $this->dish['id'], 'items' => [
                ['ingredient_id' => $salt['id'], 'quantity' => $grams, 'unit' => 'g']]])->assertUnprocessable()->assertJsonValidationErrors('items.0.quantity');
        }
        $this->api($this->admin, 'POST', 'recipes', ['product_id' => $this->dish['id'], 'items' => [
            ['ingredient_id' => $salt['id'], 'quantity' => 0.0004]]])->assertUnprocessable(); // the line itself keeps 3 decimals

        // counted in g, a 0.5 g line is fine; moving the input back to kg would make it unconsumable
        $body = ['name' => 'Sal fina', 'price' => 0, 'cost' => 1.0, 'is_ingredient' => true];
        $this->api($this->admin, 'PUT', "products/{$salt['id']}", $body + ['unit' => 'g'])->assertOk();
        $this->api($this->admin, 'POST', 'recipes', ['product_id' => $this->dish['id'], 'items' => [
            ['ingredient_id' => $salt['id'], 'quantity' => 0.5, 'unit' => 'g']]])->assertCreated();
        $this->api($this->admin, 'PUT', "products/{$salt['id']}", $body + ['unit' => 'kg'])->assertUnprocessable();
        $this->assertSame('g', $this->product($salt['id'])['unit']);
        $this->assertEqualsWithDelta(5000, $this->product($salt['id'])['stock'], 0.001);
    }

    public function test_an_ingredient_unit_cannot_be_cleared_to_skip_the_family_guard(): void
    {
        $flour = $this->ingredient('Harina de trigo', 'kg', 2.0, 10);
        $this->api($this->admin, 'POST', 'recipes', ['product_id' => $this->dish['id'], 'items' => [
            ['ingredient_id' => $flour['id'], 'quantity' => 200, 'unit' => 'g']]])->assertCreated();

        $this->api($this->admin, 'PUT', "products/{$flour['id']}", ['name' => 'Harina de trigo', 'price' => 0, 'cost' => 2.0,
            'is_ingredient' => true, 'unit' => null])->assertOk();
        $this->assertSame('kg', $this->product($flour['id'])['unit']);
        $this->fire($this->cajero, $this->dish['id']);
        $this->assertEqualsWithDelta(9.8, $this->product($flour['id'])['stock'], 0.0001);
    }

    public function test_a_product_without_recipes_stops_following_the_recipe_cost(): void
    {
        $meat = $this->ingredient('Carne de cerdo', 'kg', 8.0, 10);
        $recipe = $this->api($this->admin, 'POST', 'recipes', ['product_id' => $this->dish['id'], 'items' => [
            ['ingredient_id' => $meat['id'], 'quantity' => 250, 'unit' => 'g']]])->assertCreated()->json();
        $this->api($this->admin, 'POST', "products/{$this->dish['id']}/recipe-cost", ['sync' => true])->assertOk();

        $this->api($this->admin, 'DELETE', "recipes/{$recipe['id']}")->assertNoContent();
        $dish = $this->product($this->dish['id']);
        $this->assertFalse($dish['cost_from_recipe']); // otherwise the cost field stays locked with nothing to follow
        $this->assertEqualsWithDelta(2.0, $dish['cost'], 0.0001);
        $this->api($this->admin, 'PUT', "products/{$dish['id']}", ['name' => $dish['name'], 'price' => $dish['price'], 'cost' => 3.5,
            'cost_from_recipe' => true, 'send_to_kitchen' => true])->assertOk()->assertJsonPath('cost_from_recipe', false);
        $this->assertEqualsWithDelta(3.5, $this->product($this->dish['id'])['cost'], 0.0001);
    }
}
