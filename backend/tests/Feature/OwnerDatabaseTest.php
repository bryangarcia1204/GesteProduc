<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\Tenant\Product;
use App\Models\User;
use App\Services\TenantManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** One database per owner; businesses told apart by business_id. */
class OwnerDatabaseTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/gp-tests-'.uniqid();
        File::ensureDirectoryExists($this->dir);
        config(['tenancy.sqlite_path' => $this->dir, 'tenancy.driver' => 'sqlite']);
    }

    protected function tearDown(): void
    {
        DB::purge('tenant');
        DB::purge('legacy');
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    private function create(User $owner, string $name, string $type, bool $demo = true): Business
    {
        Sanctum::actingAs($owner);
        $res = $this->postJson('/api/businesses', ['name' => $name, 'type' => $type, 'demo_data' => $demo])->assertCreated();

        return Business::where('slug', $res->json('slug'))->firstOrFail();
    }

    private function as(User $user)
    {
        Sanctum::actingAs($user);

        return $this;
    }

    public function test_all_businesses_of_an_owner_share_one_database(): void
    {
        $owner = User::factory()->create();
        $a = $this->create($owner, 'Cantina Uno', 'cantina');
        $b = $this->create($owner, 'Restaurante Dos', 'restaurante');

        $this->assertCount(1, File::glob($this->dir.'/*.sqlite'));
        $this->assertFileExists($this->dir.'/owner-'.$owner->id.'.sqlite');
        $this->assertNull($a->fresh()->db_name);
        $this->assertSame('owner-'.$owner->id.'.sqlite', $owner->fresh()->db_name);

        // the union of modules is migrated: customers (cantina) and reservations (restaurante)
        app(TenantManager::class)->connect($a->fresh());
        $this->assertTrue(Schema::connection('tenant')->hasTable('customers'));
        $this->assertTrue(Schema::connection('tenant')->hasTable('reservations'));
        $this->assertSame(3, DB::connection('tenant')->table('settings')->where('business_id', $a->id)->count());
    }

    public function test_a_business_never_sees_the_rows_of_its_sibling(): void
    {
        $owner = User::factory()->create();
        $a = $this->create($owner, 'Cantina Uno', 'cantina');
        $b = $this->create($owner, 'Cantina Dos', 'cantina');

        $inA = $this->as($owner)->getJson("/api/b/{$a->slug}/products")->assertOk()->json();
        $inB = $this->as($owner)->getJson("/api/b/{$b->slug}/products")->assertOk()->json();
        $this->assertNotEmpty($inA);
        $this->assertEmpty(array_intersect(array_column($inA, 'id'), array_column($inB, 'id')));

        // a product id of B cannot be read through A
        $foreign = $inB[0]['id'];
        $this->as($owner)->putJson("/api/b/{$a->slug}/products/{$foreign}", ['name' => 'x', 'price' => 1])->assertNotFound();

        // the barcode is unique per business, not across the owner's businesses
        $this->as($owner)->postJson("/api/b/{$a->slug}/products", ['name' => 'P', 'price' => 1, 'barcode' => 'ABC'])->assertCreated();
        $this->as($owner)->postJson("/api/b/{$b->slug}/products", ['name' => 'P', 'price' => 1, 'barcode' => 'ABC'])->assertCreated();
        $this->as($owner)->postJson("/api/b/{$b->slug}/products", ['name' => 'Q', 'price' => 1, 'barcode' => 'ABC'])->assertUnprocessable();

        // a category of the sibling is not a valid category here
        $catB = $this->as($owner)->getJson("/api/b/{$b->slug}/categories")->json()[0]['id'];
        $this->as($owner)->postJson("/api/b/{$a->slug}/products", ['name' => 'Z', 'price' => 1, 'category_id' => $catB])->assertUnprocessable();
    }

    public function test_a_partner_only_reaches_the_business_it_belongs_to(): void
    {
        $owner = User::factory()->create();
        $partner = User::factory()->create();
        $a = $this->create($owner, 'Cantina Uno', 'cantina');
        $b = $this->create($owner, 'Cantina Dos', 'cantina');
        $a->users()->attach($partner->id, ['role' => 'admin']);

        $this->as($partner)->getJson("/api/b/{$a->slug}/products")->assertOk();
        $this->as($partner)->getJson("/api/b/{$b->slug}/products")->assertForbidden();

        $ids = array_column($this->as($partner)->getJson("/api/b/{$a->slug}/products")->json(), 'id');
        $this->assertSame(
            Product::withoutGlobalScopes()->where('business_id', $a->id)->count(),
            count($ids),
        );
    }

    public function test_queries_without_a_business_fail_closed(): void
    {
        $owner = User::factory()->create();
        $this->create($owner, 'Cantina Uno', 'cantina');

        $manager = app(TenantManager::class);
        $manager->connectOwner($owner->fresh()); // owner database, but no business chosen

        $this->expectException(\LogicException::class);
        Product::count();
    }

    public function test_deleting_a_business_keeps_its_sibling_and_the_last_one_drops_the_database(): void
    {
        $owner = User::factory()->create();
        $a = $this->create($owner, 'Cantina Uno', 'cantina');
        $b = $this->create($owner, 'Cantina Dos', 'cantina');

        $this->as($owner)->deleteJson("/api/businesses/{$a->slug}")->assertNoContent();
        $this->assertFileExists($this->dir.'/owner-'.$owner->id.'.sqlite');

        $rows = fn (int $id) => DB::connection('tenant')->table('products')->where('business_id', $id)->count();
        $manager = app(TenantManager::class);
        $manager->connect($b->fresh());
        $this->assertSame(0, $rows($a->id));
        $this->assertGreaterThan(0, $rows($b->id));
        $this->as($owner)->getJson("/api/b/{$b->slug}/products")->assertOk();

        $this->as($owner)->deleteJson("/api/businesses/{$b->slug}")->assertNoContent();
        $this->assertFileDoesNotExist($this->dir.'/owner-'.$owner->id.'.sqlite');
        $this->assertNull($owner->fresh()->db_name);

        // the owner can start again
        $this->create($owner, 'Cantina Tres', 'cantina');
        $this->assertFileExists($this->dir.'/owner-'.$owner->id.'.sqlite');
    }

    public function test_legacy_databases_are_moved_with_ids_and_relations_remapped(): void
    {
        $owner = User::factory()->create();
        $mk = function (string $slug) use ($owner) {
            $file = "legacy-$slug.sqlite";
            File::put($this->dir.'/'.$file, '');
            $biz = Business::create([
                'name' => $slug, 'slug' => $slug, 'type' => 'cantina', 'db_driver' => 'sqlite', 'db_name' => $file,
                'modules' => ['pos', 'products', 'inventory', 'cash', 'reports', 'customers'],
                'currency' => 'USD', 'status' => 'active', 'owner_id' => $owner->id, 'port' => 5300 + Business::count(),
            ]);
            $biz->users()->attach($owner->id, ['role' => 'owner']);

            \Config::set('database.connections.seed', ['driver' => 'sqlite', 'database' => $this->dir.'/'.$file, 'prefix' => '', 'foreign_key_constraints' => true]);
            DB::purge('seed');
            $db = DB::connection('seed');
            $s = $db->getSchemaBuilder();
            $s->create('settings', fn ($t) => [$t->string('key')->primary(), $t->text('value')->nullable()]);
            $s->create('categories', fn ($t) => [$t->id(), $t->string('name'), $t->timestamps()]);
            $s->create('products', fn ($t) => [$t->id(), $t->unsignedBigInteger('category_id')->nullable(), $t->string('name'), $t->timestamps()]);
            $s->create('customers', fn ($t) => [$t->id(), $t->string('name'), $t->timestamps()]);
            $s->create('orders', fn ($t) => [$t->id(), $t->unsignedBigInteger('customer_id')->nullable(), $t->decimal('total', 12, 2)->default(0), $t->timestamps()]);
            $s->create('order_items', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->unsignedBigInteger('product_id')->nullable(), $t->string('name'), $t->decimal('price', 12, 2), $t->decimal('total', 12, 2), $t->timestamps()]);
            $db->table('settings')->insert(['key' => 'currency', 'value' => 'USD']);
            $db->table('settings')->insert(['key' => 'site', 'value' => json_encode(['hidden_products' => [1, 99], 'hidden_categories' => [1], 'featured' => [1]])]);
            $db->table('categories')->insert(['id' => 1, 'name' => "cat-$slug"]);
            $db->table('products')->insert(['id' => 1, 'category_id' => 1, 'name' => "prod-$slug"]);
            $db->table('customers')->insert(['id' => 1, 'name' => "cli-$slug"]);
            $db->table('orders')->insert(['id' => 1, 'customer_id' => 1, 'total' => 5]);
            $db->table('order_items')->insert(['id' => 1, 'order_id' => 1, 'product_id' => 1, 'name' => "prod-$slug", 'price' => 5, 'total' => 5]);

            return $biz;
        };
        $one = $mk('uno');
        $two = $mk('dos');

        // before the data is moved the business is not served from an (empty) owner database
        $this->as($owner)->getJson('/api/b/uno/products')->assertStatus(503);

        $this->assertSame(0, Artisan::call('gp:consolidate', ['--dry-run' => true]));
        $this->assertNotNull($one->fresh()->db_name);
        $this->assertNull($owner->fresh()->db_name, 'a simulation must not leave the owner database behind');
        $this->assertSame([], File::glob($this->dir.'/owner-*.sqlite'));

        $this->assertSame(0, Artisan::call('gp:consolidate'));
        $this->assertNull($one->fresh()->db_name);
        $this->assertNull($two->fresh()->db_name);

        $manager = app(TenantManager::class);
        foreach ([$one, $two] as $biz) {
            $manager->connect($biz->fresh());
            $product = Product::firstOrFail();
            $this->assertSame('prod-'.$biz->slug, $product->name);
            $this->assertSame('cat-'.$biz->slug, $product->category->name);
            $order = \App\Models\Tenant\Order::with('items', 'customer')->firstOrFail();
            $this->assertSame('cli-'.$biz->slug, $order->customer->name);
            $this->assertSame($product->id, $order->items[0]->product_id);
            $this->assertSame('USD', $manager->settings()->where('key', 'currency')->value('value'));
            // ids stored in the page design follow the renumbered rows; unknown ids are dropped
            $site = json_decode($manager->settings()->where('key', 'site')->value('value'), true);
            $this->assertSame([$product->id], $site['hidden_products']);
            $this->assertSame([$product->id], $site['featured']);
            $this->assertSame([$product->category_id], $site['hidden_categories']);
        }
        // ids were renumbered: the two businesses did not collide
        $this->assertSame(2, DB::connection('tenant')->table('products')->count());

        // running again does nothing
        $this->assertSame(0, Artisan::call('gp:consolidate'));
        $this->assertSame(2, DB::connection('tenant')->table('products')->count());
    }

    public function test_order_numbers_are_a_sequence_per_business(): void
    {
        $owner = User::factory()->create();
        $a = $this->create($owner, 'Cantina Uno', 'cantina');
        $b = $this->create($owner, 'Cantina Dos', 'cantina');

        $order = function (Business $biz) use ($owner) {
            $pid = $this->as($owner)->getJson("/api/b/{$biz->slug}/products")->json()[0]['id'];

            return $this->as($owner)->postJson("/api/b/{$biz->slug}/orders", ['type' => 'counter', 'items' => [['product_id' => $pid, 'quantity' => 1]]])
                ->assertCreated()->json('code');
        };

        $this->assertSame('00001', $order($a));
        $this->assertSame('00001', $order($b));
        $this->assertSame('00002', $order($a));
    }

    public function test_a_failed_purge_stops_the_deletion_of_a_business(): void
    {
        $owner = User::factory()->create();
        $a = $this->create($owner, 'Cantina Uno', 'cantina');
        $this->create($owner, 'Cantina Dos', 'cantina');

        // make the owner's database unreachable (not a failed provisioning): the delete must not go through
        DB::purge('tenant');
        $path = $this->dir.'/owner-'.$owner->id.'.sqlite';
        rename($path, $path.'.bak');
        app()->forgetInstance(TenantManager::class);
        app()->singleton(TenantManager::class);

        $this->as($owner)->deleteJson("/api/businesses/{$a->slug}")->assertStatus(500);
        $this->assertNotNull(Business::where('slug', $a->slug)->first());
    }
}
