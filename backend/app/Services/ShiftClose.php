<?php

namespace App\Services;

use App\Models\Business;
use App\Models\Tenant\CashSession;
use App\Models\Tenant\Category;
use App\Models\Tenant\Order;
use App\Models\Tenant\Product;
use App\Models\Tenant\ShiftFinding;
use App\Models\Tenant\StockMovement;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * Closing a shift:
 *  1. Orders left open. Customer-credit orders and the ones an owner/admin chooses to carry over stay open.
 *     A marchada order nobody paid is a loss (debt of the shift's responsible). An order left WITHOUT
 *     marchar needs the worker's explanation; an owner/admin decides later whether it is charged.
 *  2. Inventory count (blind). What the system says minus what is on the shelf: the system already
 *     reflects every sale, merma, purchase and adjustment of the shift, so a shortage is unjustified and
 *     becomes a debt with a deadline (plazo) to return the product materially. Surpluses only adjust.
 *  3. Cash count: counted less than expected is a debt (as before).
 */
class ShiftClose
{
    public const DEFAULT_RETURN_DAYS = 3;

    public function __construct(private OrderCancellation $cancel, private StaffDebts $debts) {}

    /** What the person closing has to look at: products to count and orders left open. */
    public function sheet(CashSession $session): array
    {
        $orders = Order::where('status', 'open')->whereHas('items')->with('items', 'customer:id,name', 'table:id,name')->orderBy('id')->get()
            ->map(fn (Order $o) => [
                'id' => $o->id, 'code' => $o->code, 'type' => $o->type, 'table' => $o->table?->name, 'tab_name' => $o->tab_name,
                'customer' => $o->customer?->name, 'total' => (float) $o->total, 'items' => $o->items->count(),
                'kind' => $o->on_credit ? 'credit' : ($o->items->contains(fn ($i) => $i->fired_at) ? 'marchada' : 'unfired'),
                'fired_total' => round((float) $o->items->filter(fn ($i) => $i->fired_at)->sum('total'), 2),
            ])->values();

        // big catalogs: the count screen groups by category and finds products by barcode
        $products = Product::where('active', true)->where('track_stock', true)->orderBy('is_ingredient')->orderBy('name')
            ->get(['id', 'name', 'unit', 'is_ingredient', 'category_id', 'barcode']);

        return [
            'products' => $products,
            'categories' => Category::whereIn('id', $products->pluck('category_id')->filter()->unique())->orderBy('position')->orderBy('name')
                ->get(['id', 'name']),
            'orders' => $orders,
            'default_return_days' => self::DEFAULT_RETURN_DAYS,
        ];
    }

    /** Orders that stop the close until the worker explains them (kind "unfired" without an explanation). */
    public function missingExplanations(array $explanations, array $carry): array
    {
        return Order::where('status', 'open')->whereHas('items')->with('items')->get()
            ->reject(fn (Order $o) => $o->on_credit || in_array($o->id, $carry, true) || $o->items->contains(fn ($i) => $i->fired_at))
            ->filter(fn (Order $o) => blank($explanations[$o->id] ?? null))
            ->pluck('code')->values()->all();
    }

    /**
     * Applies the close. Must run inside a transaction (the caller's): any failure rolls everything back.
     *
     * @param  array{counts?: array, skip_count?: bool, return_days?: int, carry_orders?: array, explanations?: array, force?: bool}  $opts
     * @return array{orders: array, reconciliation: array, debts: array, findings: array}
     */
    public function apply(CashSession $session, User $actor, Business $business, int $responsible, bool $isAdmin, array $opts): array
    {
        $result = ['orders' => ['carried' => 0, 'charged' => 0, 'unfired' => 0], 'reconciliation' => [], 'debts' => [], 'findings' => []];
        $explanations = $opts['explanations'] ?? [];
        $carry = $isAdmin ? array_map('intval', $opts['carry_orders'] ?? []) : [];
        $returnDays = $isAdmin ? (int) ($opts['return_days'] ?? self::DEFAULT_RETURN_DAYS) : self::DEFAULT_RETURN_DAYS;

        // ---- 1. orders left open
        $open = Order::where('status', 'open')->whereHas('items')->with('items')->get();
        abort_if($open->isNotEmpty() && empty($opts['force']), 422, 'Hay órdenes abiertas. Ciérralas o confirma el cierre forzado.');

        foreach ($open as $order) {
            $fired = $order->items->contains(fn ($i) => $i->fired_at);
            if ($order->on_credit || in_array($order->id, $carry, true)) {
                $result['orders']['carried']++;

                continue;
            }
            if ($fired) {
                $r = $this->cancel->cancel($order, $actor, $business, 'Cierre de turno: marchada y sin cobrar', $responsible, false, true);
                $result['orders']['charged']++;
                if ($r['debt']) {
                    $result['debts'][] = $r['debt'];
                }

                continue;
            }
            $value = round((float) $order->items->sum('total'), 2);
            $result['findings'][] = ShiftFinding::create([
                'cash_session_id' => $session->id, 'user_id' => $responsible, 'order_id' => $order->id, 'amount' => $value,
                'explanation' => trim((string) $explanations[$order->id]),
                'details' => ['code' => $order->code, 'items' => $order->items->map(fn ($i) => [
                    'name' => $i->name, 'quantity' => (float) $i->quantity, 'price' => (float) $i->price, 'total' => (float) $i->total,
                ])->values()->all()],
            ]);
            $this->cancel->cancel($order, $actor, $business, 'Cierre de turno: sin marchar', $responsible, false, true);
            $result['orders']['unfired']++;
        }

        // ---- 2. inventory count
        if (! empty($opts['skip_count'])) {
            return $result;
        }
        $tracked = Product::lockForUpdate()->where('active', true)->where('track_stock', true)->get()->keyBy('id');
        $counts = collect($opts['counts'] ?? [])->keyBy('product_id');
        $missing = $tracked->diffKeys($counts);
        if ($missing->isNotEmpty()) {
            throw ValidationException::withMessages(['counts' => 'Falta contar: '.$missing->take(6)->pluck('name')->implode(', ')
                .($missing->count() > 6 ? ' y '.($missing->count() - 6).' más' : '').'.']);
        }

        $moves = StockMovement::where('created_at', '>=', $session->opened_at)->get()->groupBy('product_id');
        foreach ($counts as $id => $row) {
            $product = $tracked->get($id);
            if (! $product) {
                continue; // not a counted product (inactive, not tracked…)
            }
            $counted = round((float) $row['counted'], 3);
            $expected = round((float) $product->stock, 3);
            $movement = $moves->get($id, collect());
            $diff = round($counted - $expected, 3);
            $debt = null;

            if (abs($diff) >= 0.001) {
                $product->stock = $counted;
                $product->save();
                StockMovement::create([
                    'product_id' => $product->id, 'type' => 'adjust', 'quantity' => $diff, 'stock_after' => $counted,
                    'reason' => "Conteo al cerrar el turno #{$session->id}", 'user_id' => $actor->id,
                ]);

                if ($diff < 0) {
                    $short = -$diff;
                    $unitValue = (float) ($product->is_ingredient ? $product->cost : $product->price);
                    $debt = $this->debts->open($responsible, 'stock_shortage',
                        "Faltante en el cierre de turno #{$session->id}: {$short} {$product->unit} × {$product->name}", $short * $unitValue, [
                            'product_id' => $product->id, 'quantity' => $short, 'created_by' => $actor->id,
                            'due_at' => now()->addDays($returnDays),
                            'details' => ['cash_session_id' => $session->id, 'expected' => $expected, 'counted' => $counted, 'unit_price' => $unitValue,
                                'items' => [['product_id' => $product->id, 'name' => $product->name, 'quantity' => $short, 'price' => $unitValue,
                                    'total' => round($short * $unitValue, 2), 'stock_deducted' => true]]],
                        ]);
                    if ($debt) {
                        $result['debts'][] = $debt;
                    }
                }
            }

            $byType = $movement->groupBy('type')->map(fn ($g) => round($g->sum('quantity'), 3));
            if ($movement->isNotEmpty() || abs($diff) >= 0.001) {
                $result['reconciliation'][] = [
                    'product_id' => $product->id, 'name' => $product->name, 'unit' => $product->unit,
                    'opening' => round($expected - $movement->sum('quantity'), 3),
                    'movements' => $byType, 'expected' => $expected, 'counted' => $counted, 'difference' => $diff,
                    'debt_id' => $debt?->id,
                ];
            }
        }

        return $result;
    }
}
