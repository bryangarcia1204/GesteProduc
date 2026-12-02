<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Every business type only has the tables of its modules (a cafeteria has dining tables but no
 * reservations): no screen of any type may query a table its business does not have.
 */
class BusinessTypesSmokeTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/gp-tests-'.uniqid();
        File::ensureDirectoryExists($this->dir);
        config(['tenancy.sqlite_path' => $this->dir, 'tenancy.driver' => 'sqlite']);
        $this->owner = User::factory()->create();
        Sanctum::actingAs($this->owner);
    }

    protected function tearDown(): void
    {
        DB::purge('tenant');
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    /** @return array<string, array{string}> */
    public static function businessTypes(): array
    {
        return collect(array_keys(require dirname(__DIR__, 2).'/config/business_types.php'))
            ->mapWithKeys(fn (string $type) => [$type => [$type]])->all();
    }

    private function business(string $type): Business
    {
        $slug = $this->postJson('/api/businesses', ['name' => Str::headline($type).' Uno', 'type' => $type, 'demo_data' => true])
            ->assertCreated()->json('slug');

        return Business::where('slug', $slug)->firstOrFail();
    }

    #[DataProvider('businessTypes')]
    public function test_no_screen_of_the_business_type_fails_on_the_server(string $type): void
    {
        $business = $this->business($type);

        $paths = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($route) => in_array('GET', $route->methods(), true) && str_starts_with($route->uri(), 'api/b/{business}/'))
            ->map(fn ($route) => Str::after($route->uri(), 'api/b/{business}/'))
            ->reject(fn (string $path) => str_contains($path, '{'))
            ->values();

        $this->assertNotEmpty($paths);
        foreach ($paths as $path) {
            $status = $this->getJson("/api/b/{$business->slug}/{$path}")->status();
            $this->assertLessThan(500, $status, "GET {$path} falló con {$status} en un negocio de tipo {$type}.");
        }
    }

    #[DataProvider('businessTypes')]
    public function test_a_table_order_can_be_opened_when_the_type_has_tables(string $type): void
    {
        $business = $this->business($type);
        if (! $business->hasModule('tables')) {
            $this->markTestSkipped("{$type} no tiene mesas.");
        }

        $tables = $this->getJson("/api/b/{$business->slug}/tables")->assertOk()->json();
        $this->assertNotEmpty($tables);
        $product = collect($this->getJson("/api/b/{$business->slug}/products", ['active_only' => 1])->assertOk()->json())
            ->first(fn (array $p) => ! $p['is_ingredient'] && (! $p['track_stock'] || $p['stock'] > 0));

        $this->postJson("/api/b/{$business->slug}/orders", [
            'type' => 'table', 'table_id' => $tables[0]['id'],
            'items' => [['product_id' => $product['id'], 'quantity' => 1]],
        ])->assertCreated();

        $this->assertSame('occupied', collect($this->getJson("/api/b/{$business->slug}/tables")->json())->firstWhere('id', $tables[0]['id'])['status']);
    }

    public function test_a_business_without_reservations_rejects_seating_one(): void
    {
        $business = $this->business('cafeteria');
        $table = $this->getJson("/api/b/{$business->slug}/tables")->assertOk()->json()[0];
        $product = collect($this->getJson("/api/b/{$business->slug}/products")->json())->firstWhere('is_ingredient', false);

        $this->postJson("/api/b/{$business->slug}/orders", [
            'type' => 'table', 'table_id' => $table['id'], 'reservation_id' => 1,
            'items' => [['product_id' => $product['id'], 'quantity' => 1]],
        ])->assertUnprocessable()->assertJsonValidationErrors('reservation_id');
    }
}
