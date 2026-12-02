<?php

namespace App\Http\Controllers\Tenant;

use App\Models\Tenant\Order;
use App\Models\Tenant\OrderItem;
use App\Models\Tenant\Recipe;
use App\Services\OrderAudit;
use App\Services\OrderFlow;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Kitchen / bar display: items waiting to be prepared. Every state change and variation is audited. */
class KitchenController extends TenantController
{
    public function __construct(private OrderFlow $flow, private OrderAudit $audit) {}

    public function index()
    {
        return OrderItem::with(
            'order:id,code,type,table_id,tab_name,notes,created_at', 'order.table:id,name',
            'product:id,name', 'product.recipes.items.ingredient:id,name,unit,stock', 'consumptions',
        )
            ->whereIn('kitchen_status', ['pending', 'preparing', 'ready'])
            ->whereHas('order', fn ($q) => $q->where('status', 'open')) // paid / cancelled orders leave the screen
            ->orderBy('created_at')
            ->get()
            ->groupBy('order_id')
            ->map(fn ($items) => [
                'order' => $items->first()->order,
                'items' => $items->map(fn (OrderItem $i) => $this->present($i))->values(),
            ])->values();
    }

    /** Order of the kitchen states: a line only moves forward, only an owner/admin can roll it back. */
    private const FLOW = ['pending' => 0, 'preparing' => 1, 'ready' => 2, 'served' => 3];

    public function update(Request $request, $business, int $itemId)
    {
        $data = $request->validate([
            'kitchen_status' => ['required', Rule::in(array_keys(self::FLOW))],
        ]);
        $isAdmin = in_array($request->attributes->get('role'), ['owner', 'admin'], true);

        return $this->tenantDb()->transaction(function () use ($request, $itemId, $data, $isAdmin) {
            [$order, $item] = $this->lockOrderThenItem($itemId, fn ($q) => $q->whereNotNull('kitchen_status')->whereNotNull('fired_at'));
            abort_unless($order->status === 'open', 404);

            // going back would turn a delivered (charged) or prepared (merma) line into a free restore
            $back = (self::FLOW[$data['kitchen_status']] ?? 0) < (self::FLOW[$item->kitchen_status] ?? 0);
            abort_if(! $isAdmin && $back, 403,
                'Un producto no puede retroceder de estado. Pídelo al dueño o a un administrador.');
            // an owner/admin steps back one state at a time (each step is a separate entry of the trail)
            abort_if($back && (self::FLOW[$item->kitchen_status] ?? 0) - self::FLOW[$data['kitchen_status']] > 1, 422,
                'Solo se puede retroceder un estado a la vez.');
            $from = $item->kitchen_status;

            // the preparation clock starts when it moves to "preparando"; the alert is shown on the screen
            // when the time is up, but the item only becomes "listo" when the preparer says so
            if ($data['kitchen_status'] === 'preparing' && ! $item->prep_started_at) {
                $data['prep_started_at'] = now();
            }
            if ($data['kitchen_status'] === 'pending') {
                $data['prep_started_at'] = null;
            }
            $item->update($data);
            if ($from !== $item->kitchen_status) {
                $this->audit->kitchenStatus($item, $order, $request->user(), $from, $item->kitchen_status, $back);
            }

            return $item;
        });
    }

    /** The preparer switches the line to another recipe (a variation) while it is not ready yet; the reason is kept. */
    public function changeRecipe(Request $request, $business, int $itemId)
    {
        $data = $request->validate([
            'recipe_id' => ['required', 'integer', $this->exists('recipes')],
            'reason' => ['required', 'string', 'max:190'],
        ], ['reason.required' => 'Indica el motivo del cambio de variación.']);

        return $this->tenantDb()->transaction(function () use ($request, $itemId, $data) {
            [$order, $item] = $this->lockOrderThenItem($itemId,
                fn ($q) => $q->whereNotNull('fired_at')->whereIn('kitchen_status', ['pending', 'preparing']));
            abort_unless($order->status === 'open', 404);
            $recipe = Recipe::with('items')->findOrFail($data['recipe_id']);
            abort_unless($recipe->product_id === $item->product_id, 422, 'Esa receta no es de este producto.');
            abort_if($recipe->items->isEmpty(), 422, 'La receta no tiene ingredientes.');

            if ($item->recipe_id !== $recipe->id) {
                $fromId = $item->recipe_id;
                $fromName = $fromId ? Recipe::whereKey($fromId)->value('name') : null;
                $this->flow->swapRecipe($item, $order, $recipe, $request->user());
                $this->audit->variation($item, $order, $request->user(), $fromName, $recipe->name, $fromId, $recipe->id, $data['reason']);
            }

            return $this->present($item->fresh(['product.recipes.items.ingredient', 'consumptions']));
        });
    }

    /**
     * Lock order shared by every path that touches marchada lines (kitchen states, variations,
     * cancellation, payment): the ORDER row first, then the line. The line is located without a
     * lock only to learn its order, and read again once both are locked.
     *
     * @param  callable(Builder): mixed  $scope  conditions the line must meet
     * @return array{0: Order, 1: OrderItem}
     */
    private function lockOrderThenItem(int $itemId, callable $scope): array
    {
        $orderId = OrderItem::whereKey($itemId)->value('order_id');
        abort_unless($orderId, 404);
        $order = Order::lockForUpdate()->findOrFail($orderId);
        $query = OrderItem::lockForUpdate()->where('order_id', $order->id);
        $scope($query);

        return [$order, $query->findOrFail($itemId)];
    }

    private function present(OrderItem $i): array
    {
        $options = $i->product?->recipes->sortByDesc('is_default')->map(fn (Recipe $r) => [
            'id' => $r->id, 'name' => $r->name, 'is_default' => $r->is_default, 'prep_minutes' => $r->prep_minutes,
            'lines' => $r->items->map(fn ($l) => [
                'ingredient_id' => $l->ingredient_id, 'name' => $l->ingredient?->name, 'unit' => $l->ingredient?->unit,
                'needed' => round($l->quantityIn($l->ingredient?->unit) * $i->quantity, 3), 'stock' => (float) ($l->ingredient?->stock ?? 0),
            ])->values(),
        ])->values() ?? collect();

        return $i->only(['id', 'order_id', 'product_id', 'name', 'quantity', 'notes', 'kitchen_status', 'recipe_id', 'prep_minutes', 'prep_started_at', 'created_at'])
            + [
                'order' => $i->order,
                'recipe_options' => $options,
                'consumed' => $i->consumptions->where('status', 'used')->map(fn ($c) => $c->only(['ingredient_id', 'name', 'unit', 'quantity']))->values(),
            ];
    }
}
