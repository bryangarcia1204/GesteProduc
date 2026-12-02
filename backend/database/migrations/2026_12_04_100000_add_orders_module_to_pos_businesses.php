<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Cantinas and points of sale could save an order but had no screen to find it again.
 * They now get the "orders" module (open / saved orders), like the other business types.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (DB::table('businesses')->whereIn('type', ['cantina', 'punto_venta'])->get(['id', 'modules']) as $b) {
            $modules = json_decode($b->modules, true) ?: [];
            if (! in_array('orders', $modules, true)) {
                $modules[] = 'orders';
                DB::table('businesses')->where('id', $b->id)->update(['modules' => json_encode(array_values($modules))]);
            }
        }
    }

    public function down(): void
    {
        foreach (DB::table('businesses')->whereIn('type', ['cantina', 'punto_venta'])->get(['id', 'modules']) as $b) {
            $modules = array_values(array_diff(json_decode($b->modules, true) ?: [], ['orders']));
            DB::table('businesses')->where('id', $b->id)->update(['modules' => json_encode($modules)]);
        }
    }
};
