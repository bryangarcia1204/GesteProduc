<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Minor improvements (pendiente 5.10):
 *  - wastes.unit: the unit of the quantity when the merma was recorded. A kg → g change of the
 *    product no longer re-labels old rows. Existing rows take the product's current unit.
 *  - unit costs with 6 decimals (products.cost, wastes.unit_cost, order_item_ingredients.unit_cost):
 *    a cost per kg divided by 1000 (kg → g) keeps its value instead of being rounded to 4 decimals.
 *    16 digits keep the 10 integer digits the columns already had.
 *  - summary columns on cash_sessions, so the close history does not have to load every close_report
 *    (big JSON) to show its list. Filled at close; backfilled here from the existing reports.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('wastes', function (Blueprint $table) {
            $table->string('unit', 12)->nullable();
        });

        // same as 0009 (works on sqlite, mysql and pgsql)
        Schema::table('products', fn (Blueprint $t) => $t->decimal('cost', 16, 6)->default(0)->change());
        Schema::table('wastes', fn (Blueprint $t) => $t->decimal('unit_cost', 16, 6)->default(0)->change());
        Schema::table('order_item_ingredients', fn (Blueprint $t) => $t->decimal('unit_cost', 16, 6)->default(0)->change());

        Schema::table('cash_sessions', function (Blueprint $table) {
            $table->boolean('has_close_report')->default(false);
            $table->unsignedInteger('close_stock_shortages')->nullable(); // products counted below what the system said
            $table->unsignedInteger('close_debts_count')->nullable();     // debts the close created
            $table->decimal('close_debts_total', 12, 2)->nullable();
            $table->boolean('close_skip_count')->nullable();              // closed without the inventory count
        });

        // ---- backfill: unit of the old merma rows = the product's current unit
        foreach (DB::table('products')->select('unit')->distinct()->pluck('unit') as $unit) {
            DB::table('wastes')->whereNull('unit')
                ->whereIn('product_id', DB::table('products')->where('unit', $unit)->select('id'))
                ->update(['unit' => $unit ?: 'u']);
        }

        // ---- backfill: summary of the closes that already have a report (decoded in PHP: portable)
        DB::table('cash_sessions')->whereNotNull('close_report')->select(['id', 'close_report'])
            ->chunkById(50, function ($sessions) {
                foreach ($sessions as $s) {
                    $report = json_decode((string) $s->close_report, true);
                    if (! is_array($report)) {
                        continue;
                    }
                    DB::table('cash_sessions')->where('id', $s->id)->update(self::summary($report));
                }
            });
    }

    /** The same summary CashController stores when a shift closes. */
    public static function summary(array $report): array
    {
        $debts = collect($report['debts'] ?? []);

        return [
            'has_close_report' => true,
            'close_stock_shortages' => collect($report['reconciliation'] ?? [])->filter(fn ($r) => ($r['difference'] ?? 0) < 0)->count(),
            'close_debts_count' => $debts->count(),
            'close_debts_total' => round((float) $debts->sum('amount'), 2),
            'close_skip_count' => isset($report['skip_count']) ? (bool) $report['skip_count'] : null,
        ];
    }

    public function down(): void
    {
        Schema::table('cash_sessions', fn (Blueprint $t) => $t->dropColumn([
            'has_close_report', 'close_stock_shortages', 'close_debts_count', 'close_debts_total', 'close_skip_count',
        ]));
        Schema::table('order_item_ingredients', fn (Blueprint $t) => $t->decimal('unit_cost', 14, 4)->default(0)->change());
        Schema::table('wastes', fn (Blueprint $t) => $t->decimal('unit_cost', 14, 4)->default(0)->change());
        Schema::table('products', fn (Blueprint $t) => $t->decimal('cost', 14, 4)->default(0)->change());
        Schema::table('wastes', fn (Blueprint $t) => $t->dropColumn('unit'));
    }
};
