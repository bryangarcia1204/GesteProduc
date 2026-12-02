<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\Tenant\Reservation;
use App\Models\User;
use App\Services\TenantManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Pending items 1.1–1.4 (maintenance commands) and 4.12 (no-shows, reservation alerts, tables out of service). */
class PendingCommandsTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/gp-tests-'.uniqid();
        File::ensureDirectoryExists($this->dir);
        config(['tenancy.sqlite_path' => $this->dir, 'tenancy.driver' => 'sqlite', 'tenancy.backup.path' => $this->dir.'/backups']);
    }

    protected function tearDown(): void
    {
        DB::purge('tenant');
        DB::purge('legacy');
        DB::purge('seed');
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    /** A business still in its old per-business SQLite database (before gp:consolidate). */
    private function legacyBusiness(User $owner, string $slug): Business
    {
        $file = "legacy-$slug.sqlite";
        File::put($this->dir.'/'.$file, '');
        $biz = Business::create([
            'name' => $slug, 'slug' => $slug, 'type' => 'cantina', 'db_driver' => 'sqlite', 'db_name' => $file,
            'modules' => ['pos', 'products', 'inventory', 'cash', 'reports', 'customers'],
            'currency' => 'USD', 'status' => 'active', 'owner_id' => $owner->id, 'port' => 5300 + Business::count(),
        ]);
        $biz->users()->attach($owner->id, ['role' => 'owner']);

        $db = $this->legacyDb($file);
        $s = $db->getSchemaBuilder();
        $s->create('settings', fn ($t) => [$t->string('key')->primary(), $t->text('value')->nullable()]);
        $s->create('categories', fn ($t) => [$t->id(), $t->string('name'), $t->timestamps()]);
        $s->create('products', fn ($t) => [$t->id(), $t->unsignedBigInteger('category_id')->nullable(), $t->string('name'), $t->timestamps()]);
        $db->table('settings')->insert(['key' => 'currency', 'value' => 'USD']);
        $db->table('categories')->insert(['id' => 1, 'name' => "cat-$slug"]);
        $db->table('products')->insert([['id' => 1, 'category_id' => 1, 'name' => "a-$slug"], ['id' => 2, 'category_id' => 1, 'name' => "b-$slug"]]);

        return $biz;
    }

    private function legacyDb(string $file)
    {
        Config::set('database.connections.seed', ['driver' => 'sqlite', 'database' => $this->dir.'/'.$file, 'prefix' => '', 'foreign_key_constraints' => true]);
        DB::purge('seed');

        return DB::connection('seed');
    }

    /** Simulates a run that died after committing the copy and before clearing businesses.db_name. */
    private function interruptedAfterCopy(Business $biz): void
    {
        $file = $biz->db_name;
        $this->assertSame(0, Artisan::call('gp:consolidate', ['slug' => $biz->slug]));
        $biz->refresh()->forceFill(['db_driver' => 'sqlite', 'db_name' => $file])->save();
    }

    private function productsInOwnerDb(Business $biz): int
    {
        app(TenantManager::class)->connect($biz->fresh());

        return DB::connection('tenant')->table('products')->where('business_id', $biz->id)->count();
    }

    // ------------------------------------------------------------------ 1.1

    public function test_rerunning_after_an_interrupted_consolidation_only_finishes_it(): void
    {
        $owner = User::factory()->create();
        $biz = $this->legacyBusiness($owner, 'uno');
        $this->interruptedAfterCopy($biz);

        // the data is already there and every count matches: no second copy, only db_name is cleared
        $this->artisan('gp:consolidate')->expectsOutputToContain('solo se completó')->assertExitCode(0);
        $this->assertNull($biz->fresh()->db_name);
        $this->assertSame(2, $this->productsInOwnerDb($biz));
    }

    public function test_finish_option_clears_db_name_and_archives_without_copying(): void
    {
        $owner = User::factory()->create();
        $biz = $this->legacyBusiness($owner, 'uno');
        $this->interruptedAfterCopy($biz);

        // a dry run of --finish changes nothing
        $this->artisan('gp:consolidate', ['--finish' => true, '--dry-run' => true])->expectsOutputToContain('[simulación]')->assertExitCode(0);
        $this->assertNotNull($biz->fresh()->db_name);

        $this->assertSame(0, Artisan::call('gp:consolidate', ['--finish' => true, '--archive' => true]));
        $this->assertNull($biz->fresh()->db_name);
        $this->assertSame(2, $this->productsInOwnerDb($biz));
        $this->assertFileDoesNotExist($this->dir.'/legacy-uno.sqlite');
        $this->assertFileExists($this->dir.'/legacy/legacy-uno.sqlite');
    }

    public function test_finish_refuses_when_the_counts_do_not_match_or_nothing_was_copied(): void
    {
        $owner = User::factory()->create();
        $copied = $this->legacyBusiness($owner, 'uno');
        $this->interruptedAfterCopy($copied);
        // the old database got another row after the copy: the copy is not trusted
        $this->legacyDb('legacy-uno.sqlite')->table('products')->insert(['id' => 3, 'category_id' => 1, 'name' => 'nuevo']);

        $this->artisan('gp:consolidate', ['slug' => 'uno'])->expectsOutputToContain('products: 3 ≠ 2')->assertExitCode(1);
        $this->assertNotNull($copied->fresh()->db_name);

        // --finish never copies: a business whose data is not in the owner's database is refused
        $pending = $this->legacyBusiness($owner, 'dos');
        $this->artisan('gp:consolidate', ['slug' => 'dos', '--finish' => true])->expectsOutputToContain('no están en la BD del dueño')->assertExitCode(1);
        $this->assertNotNull($pending->fresh()->db_name);
    }

    public function test_a_copy_with_rows_only_in_secondary_tables_is_detected_and_not_duplicated(): void
    {
        $owner = User::factory()->create();
        $biz = $this->legacyBusiness($owner, 'uno');
        // only a category: no products, orders or settings that a narrower "already copied" check would look at
        $legacy = $this->legacyDb('legacy-uno.sqlite');
        $legacy->table('products')->delete();
        $legacy->table('settings')->delete();
        DB::purge('seed');
        $this->interruptedAfterCopy($biz);

        $this->artisan('gp:consolidate')->expectsOutputToContain('solo se completó')->assertExitCode(0);
        $this->assertNull($biz->fresh()->db_name);
        app(TenantManager::class)->connect($biz->fresh());
        $this->assertSame(1, DB::connection('tenant')->table('categories')->where('business_id', $biz->id)->count());
    }

    // ------------------------------------------------------------------ 1.4

    public function test_drop_legacy_deletes_the_old_database_after_the_verified_copy_and_asks_first(): void
    {
        $owner = User::factory()->create();
        $one = $this->legacyBusiness($owner, 'uno');
        $two = $this->legacyBusiness($owner, 'dos');

        // without --force it asks; a non-interactive run answers "no" and keeps the old database
        $this->assertSame(0, Artisan::call('gp:consolidate', ['slug' => 'uno', '--drop-legacy' => true, '--no-interaction' => true]));
        $this->assertNull($one->fresh()->db_name);
        $this->assertFileExists($this->dir.'/legacy-uno.sqlite');

        $this->assertSame(0, Artisan::call('gp:consolidate', ['slug' => 'dos', '--drop-legacy' => true, '--force' => true]));
        $this->assertNull($two->fresh()->db_name);
        $this->assertFileDoesNotExist($this->dir.'/legacy-dos.sqlite');
        $this->assertSame(2, $this->productsInOwnerDb($two));
    }

    // ------------------------------------------------------------------ 1.2

    public function test_backup_includes_the_old_databases_not_yet_consolidated(): void
    {
        $owner = User::factory()->create();
        $biz = $this->legacyBusiness($owner, 'uno');

        Artisan::call('gp:backup');
        $this->assertStringContainsString('✔ negocio uno', Artisan::output());
        $files = File::glob($this->dir.'/backups/*/legacy/business-'.$biz->id.'-uno.sqlite');
        $this->assertCount(1, $files);

        Config::set('database.connections.copy', ['driver' => 'sqlite', 'database' => $files[0], 'prefix' => '']);
        $this->assertSame(2, DB::connection('copy')->table('products')->count());
        DB::purge('copy');
    }

    // ------------------------------------------------------------------ 1.3

    public function test_tenants_migrate_accepts_an_owner_id_or_a_business_slug_and_rejects_the_rest(): void
    {
        $owner = User::factory()->create();
        Sanctum::actingAs($owner);
        $slug = $this->postJson('/api/businesses', ['name' => 'Bar Uno', 'type' => 'bar', 'demo_data' => false])->assertCreated()->json('slug');

        $this->artisan('tenants:migrate', ['owner' => (string) $owner->id])->expectsOutputToContain("✔ dueño #{$owner->id}")->assertExitCode(0);
        $this->artisan('tenants:migrate', ['owner' => $slug])->expectsOutputToContain("✔ dueño #{$owner->id}")->assertExitCode(0);

        $this->artisan('tenants:migrate', ['owner' => 'no-existe'])->expectsOutputToContain('No existe un dueño')->assertExitCode(1);
        $this->artisan('tenants:migrate', ['owner' => '999999'])->assertExitCode(1);

        $withoutDb = User::factory()->create();
        $this->artisan('tenants:migrate', ['owner' => (string) $withoutDb->id])->expectsOutputToContain('todavía no tiene base de datos')->assertExitCode(1);
    }

    // ------------------------------------------------------------------ 4.12

    private function restaurant(User $owner, User $cajero): Business
    {
        Sanctum::actingAs($owner);
        $slug = $this->postJson('/api/businesses', ['name' => 'Resto', 'type' => 'restaurante', 'demo_data' => true])->assertCreated()->json('slug');
        $b = Business::where('slug', $slug)->firstOrFail();
        $b->users()->attach($cajero->id, ['role' => 'cajero']);

        return $b;
    }

    private function api(Business $b, User $u, string $method, string $path, array $body = [])
    {
        Sanctum::actingAs($u);

        return $this->json($method, "/api/b/{$b->slug}/".$path, $body);
    }

    private function reserve(Business $b, User $u, string $name, $at, ?int $tableId = null)
    {
        return $this->api($b, $u, 'POST', 'reservations', ['customer_name' => $name, 'table_id' => $tableId,
            'reserved_at' => $at->toDateTimeString(), 'status' => 'confirmed']);
    }

    public function test_reservations_past_the_tolerance_become_no_show_lazily_and_from_the_scheduler(): void
    {
        $owner = User::factory()->create();
        $cajero = User::factory()->create();
        $b = $this->restaurant($owner, $cajero);

        $late = $this->reserve($b, $cajero, 'Tarde', now()->subMinutes(20))->assertCreated()->json();
        $gone = $this->reserve($b, $cajero, 'Ausente', now()->subMinutes(45))->assertCreated()->json();
        $statuses = collect($this->api($b, $cajero, 'GET', 'reservations', [])->json())->pluck('status', 'id');
        $this->assertSame('confirmed', $statuses[$late['id']], 'still inside the 30 min tolerance');
        $this->assertSame('no_show', $statuses[$gone['id']]);

        // the scheduled command does the same without anybody opening the screen
        $this->travel(15)->minutes();
        $this->assertSame(0, Artisan::call('gp:no-shows'));
        $this->assertStringContainsString('1 reservación(es)', Artisan::output());
        app(TenantManager::class)->connect($b->fresh());
        $this->assertSame('no_show', Reservation::find($late['id'])->status);
    }

    public function test_alerts_list_upcoming_and_late_reservations(): void
    {
        $owner = User::factory()->create();
        $cajero = User::factory()->create();
        $b = $this->restaurant($owner, $cajero);

        $soon = $this->reserve($b, $cajero, 'Pronto', now()->addMinutes(40))->json();
        $this->reserve($b, $cajero, 'Luego', now()->addHours(3));
        $late = $this->reserve($b, $cajero, 'Tarde', now()->subMinutes(10))->json();

        $alerts = $this->api($b, $cajero, 'GET', 'reservations/alerts')->assertOk()->json();
        $this->assertSame([$soon['id']], array_column($alerts['upcoming'], 'id'));
        $this->assertSame([$late['id']], array_column($alerts['late'], 'id'));
        $this->assertSame(10, $alerts['late'][0]['minutes_late']);
        $this->assertSame(30, $alerts['tolerance']);
    }

    public function test_a_table_out_of_service_can_be_neither_reserved_nor_opened(): void
    {
        $owner = User::factory()->create();
        $cajero = User::factory()->create();
        $b = $this->restaurant($owner, $cajero);
        [$table, $other] = $this->api($b, $cajero, 'GET', 'tables')->json();

        // a reservation later today, before the table breaks
        $booked = $this->reserve($b, $cajero, 'Familia', now()->addHours(3), $table['id'])->assertCreated()->json();

        // only an owner/admin changes the manual state
        $this->api($b, $cajero, 'PUT', "tables/{$table['id']}", ['status' => 'out_of_service'])->assertForbidden();
        $res = $this->api($b, $owner, 'PUT', "tables/{$table['id']}", ['status' => 'out_of_service'])->assertOk()->json();
        $this->assertStringContainsString('1 reservación', $res['warning']);

        $t = collect($this->api($b, $cajero, 'GET', 'tables')->json())->firstWhere('id', $table['id']);
        $this->assertSame('out_of_service', $t['status']);
        $this->assertTrue($t['out_of_service']);
        $this->assertSame([$booked['id']], array_column($this->api($b, $cajero, 'GET', 'reservations/alerts')->json('out_of_service'), 'id'));

        // not reservable, not seatable (not even forced by the owner), and orders cannot move onto it
        $this->reserve($b, $cajero, 'Otro', now()->addDays(1), $table['id'])->assertUnprocessable()->assertJsonValidationErrors('table_id');
        $this->api($b, $cajero, 'PUT', "reservations/{$booked['id']}", ['status' => 'seated'])->assertUnprocessable();
        $this->api($b, $owner, 'POST', 'orders', ['type' => 'table', 'table_id' => $table['id'], 'items' => [], 'force_reservation' => true])->assertUnprocessable();
        $order = $this->api($b, $cajero, 'POST', 'orders', ['type' => 'table', 'table_id' => $other['id'], 'items' => []])->assertCreated()->json();
        $this->api($b, $cajero, 'PUT', "orders/{$order['id']}", ['table_id' => $table['id']])->assertUnprocessable();

        // the reservation on it can still be edited or moved to another table
        $this->api($b, $cajero, 'PUT', "reservations/{$booked['id']}", ['notes' => 'cambiar de mesa'])->assertOk();

        // a cancelled / no-show reservation cannot be brought back to life on it
        $this->api($b, $cajero, 'PUT', "reservations/{$booked['id']}", ['status' => 'cancelled'])->assertOk();
        $this->api($b, $cajero, 'PUT', "reservations/{$booked['id']}", ['status' => 'pending'])->assertUnprocessable();
        // ...but it can be unassigned (table_id null must not fall back to the broken table) and reactivated without a table
        $this->api($b, $cajero, 'PUT', "reservations/{$booked['id']}", ['table_id' => null, 'status' => 'confirmed'])->assertOk()
            ->assertJsonPath('table_id', null)->assertJsonPath('status', 'confirmed');
        $this->api($b, $cajero, 'PUT', "reservations/{$booked['id']}", ['table_id' => $table['id']])->assertUnprocessable();

        // a table with an open order cannot be taken out of service; sending back the row as listed changes nothing
        $this->api($b, $owner, 'PUT', "tables/{$other['id']}", ['status' => 'out_of_service'])->assertStatus(422);
        $this->api($b, $cajero, 'PUT', "tables/{$other['id']}", ['name' => 'Mesa 2', 'status' => 'occupied'])->assertOk();

        // back in service
        $this->api($b, $owner, 'PUT', "tables/{$table['id']}", ['status' => 'free'])->assertOk();
        $this->assertSame('free', collect($this->api($b, $cajero, 'GET', 'tables')->json())->firstWhere('id', $table['id'])['status']);
        $this->api($b, $cajero, 'POST', 'orders', ['type' => 'table', 'table_id' => $table['id'], 'items' => []])->assertCreated();
    }
}
