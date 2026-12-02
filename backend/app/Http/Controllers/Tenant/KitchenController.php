<?php

namespace App\Http\Controllers\Tenant;

use App\Models\Tenant\OrderItem;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Kitchen / bar display: items waiting to be prepared. */
class KitchenController extends TenantController
{
    public function index()
    {
        return OrderItem::with('order:id,code,type,table_id,tab_name,notes,created_at', 'order.table:id,name')
            ->whereIn('kitchen_status', ['pending', 'preparing', 'ready'])
            ->whereHas('order', fn ($q) => $q->where('status', 'open')) // paid / cancelled orders leave the screen
            ->orderBy('created_at')
            ->get()
            ->groupBy('order_id')
            ->map(fn ($items) => [
                'order' => $items->first()->order,
                'items' => $items->values(),
            ])->values();
    }

    public function update(Request $request, $business, int $itemId)
    {
        $data = $request->validate([
            'kitchen_status' => ['required', Rule::in(['pending', 'preparing', 'ready', 'served'])],
        ]);
        $item = OrderItem::whereNotNull('kitchen_status')->whereNotNull('fired_at')
            ->whereHas('order', fn ($q) => $q->where('status', 'open'))->findOrFail($itemId);
        $item->update($data);

        return $item;
    }
}
