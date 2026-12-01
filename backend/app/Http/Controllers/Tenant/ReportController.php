<?php

namespace App\Http\Controllers\Tenant;

use App\Models\Tenant\Customer;
use App\Models\Tenant\Order;
use App\Models\Tenant\OrderItem;
use App\Models\Tenant\Product;
use App\Models\Tenant\Reservation;
use Carbon\CarbonImmutable;
use Carbon\CarbonPeriod;
use Illuminate\Http\Request;

/**
 * Aggregations are done in PHP so they work the same on SQLite, MySQL and PostgreSQL.
 */
class ReportController extends TenantController
{
    public function dashboard(Request $request)
    {
        $business = $this->business($request);
        $today = CarbonImmutable::today();

        $week = $this->paidOrders($today->subDays(6), $today->endOfDay());
        $todayOrders = $week->filter(fn ($o) => $o->paid_at->isSameDay($today));

        $data = [
            'today' => [
                'sales' => round($todayOrders->sum('total'), 2),
                'orders' => $todayOrders->count(),
                'avg_ticket' => $todayOrders->count() ? round($todayOrders->avg('total'), 2) : 0,
            ],
            'open_orders' => Order::where('status', 'open')->count(),
            'low_stock' => Product::where('track_stock', true)->where('active', true)->whereColumn('stock', '<=', 'min_stock')->count(),
            'last_7_days' => $this->series($week, $today->subDays(6), $today),
            'top_products_today' => $this->topProducts($this->paidQuery($today, $today->endOfDay())->select('id'), 5),
            'cash_open' => (bool) $this->openCashSession(),
        ];

        if ($business->hasModule('customers')) {
            $data['receivables'] = round((float) Customer::sum('balance'), 2);
        }
        if ($business->hasModule('reservations')) {
            $data['reservations_today'] = Reservation::whereDate('reserved_at', $today->toDateString())
                ->whereNotIn('status', ['cancelled', 'no_show'])->count();
        }
        if ($business->hasModule('kitchen')) {
            $data['kitchen_pending'] = OrderItem::whereIn('kitchen_status', ['pending', 'preparing'])->count();
        }
        if ($business->hasModule('tables')) {
            $data['tables_occupied'] = Order::where('status', 'open')->where('type', 'table')->count();
        }

        return $data;
    }

    public function sales(Request $request)
    {
        $request->validate(['from' => 'nullable|date', 'to' => 'nullable|date']);
        $from = CarbonImmutable::parse($request->input('from', now()->subDays(29)->toDateString()))->startOfDay();
        $to = CarbonImmutable::parse($request->input('to', now()->toDateString()))->endOfDay();

        $orders = $this->paidOrders($from, $to);
        $ids = $this->paidQuery($from, $to)->select('id');

        $items = OrderItem::whereIn('order_id', $ids)->with('product:id,category_id,cost', 'product.category:id,name')->get();
        $cost = $items->sum(fn ($i) => ($i->product->cost ?? 0) * $i->quantity);

        return [
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'totals' => [
                'sales' => round($orders->sum('total'), 2),
                'orders' => $orders->count(),
                'avg_ticket' => $orders->count() ? round($orders->avg('total'), 2) : 0,
                'discounts' => round($orders->sum('discount'), 2),
                'estimated_cost' => round($cost, 2),
                'estimated_profit' => round($orders->sum('total') - $cost, 2),
            ],
            'by_day' => $this->series($orders, $from, $to),
            'by_method' => $orders->groupBy('payment_method')->map(fn ($g, $k) => [
                'method' => $k, 'orders' => $g->count(), 'total' => round($g->sum('total'), 2),
            ])->values(),
            'by_type' => $orders->groupBy('type')->map(fn ($g, $k) => [
                'type' => $k, 'orders' => $g->count(), 'total' => round($g->sum('total'), 2),
            ])->values(),
            'by_hour' => collect(range(0, 23))->map(fn ($h) => [
                'hour' => $h,
                'total' => round($orders->filter(fn ($o) => (int) $o->paid_at->format('G') === $h)->sum('total'), 2),
            ]),
            'by_category' => $items->groupBy(fn ($i) => $i->product?->category?->name ?? 'Sin categoría')
                ->map(fn ($g, $k) => ['category' => $k, 'quantity' => $g->sum('quantity'), 'total' => round($g->sum('total'), 2)])
                ->sortByDesc('total')->values(),
            'top_products' => $this->topProducts($ids, 15),
        ];
    }

    private function paidQuery($from, $to)
    {
        return Order::where('status', 'paid')->whereBetween('paid_at', [$from, $to]);
    }

    private function paidOrders($from, $to)
    {
        return $this->paidQuery($from, $to)->get(['id', 'type', 'total', 'discount', 'payment_method', 'paid_at']);
    }

    private function series($orders, $from, $to): array
    {
        $byDay = $orders->groupBy(fn ($o) => $o->paid_at->toDateString());

        return collect(CarbonPeriod::create($from->startOfDay(), $to->startOfDay()))
            ->map(fn ($d) => [
                'date' => $d->toDateString(),
                'total' => round(($byDay[$d->toDateString()] ?? collect())->sum('total'), 2),
                'orders' => ($byDay[$d->toDateString()] ?? collect())->count(),
            ])->values()->all();
    }

    private function topProducts($orderIds, int $limit)
    {
        return OrderItem::whereIn('order_id', $orderIds)->get(['name', 'quantity', 'total'])
            ->groupBy('name')
            ->map(fn ($g, $name) => ['name' => $name, 'quantity' => $g->sum('quantity'), 'total' => round($g->sum('total'), 2)])
            ->sortByDesc('total')->take($limit)->values();
    }
}
