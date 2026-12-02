<?php

namespace App\Services;

use App\Models\Business;
use App\Models\Tenant\DiningTable;
use App\Models\Tenant\ItemIngredient;
use App\Models\Tenant\Order;
use App\Models\Tenant\Product;
use App\Models\Tenant\Reservation;
use App\Models\Tenant\StaffDebt;
use App\Models\Tenant\Waste;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * Cancels an open order (also used when a shift is closed with orders left open).
 *  - Nothing marchado yet: it simply closes (the inventory was never touched).
 *  - Marchado: what happened to each line decides who pays for it:
 *      not started in the kitchen (draft / pending) -> ingredients go back, free;
 *      preparing or ready -> the preparer already used them: merma, nobody is charged;
 *      delivered (served) or taken off the shelf -> the customer has it: a debt of the responsible worker
 *      (an owner/admin may waive it: then it is merma).
 *  - A customer's credit for the order is reversed (the customer does not owe what the worker lost).
 */
class OrderCancellation
{
    public function __construct(private OrderFlow $flow, private StaffDebts $debts, private CreditService $credit, private OrderAudit $audit) {}

    /**
     * Lock order (same as the kitchen and the payment): the ORDER row first, then its lines, so the
     * kitchen state each line is classified with cannot change underneath it. The order is locked
     * again here (a no-op when the caller already did) so every caller follows that order.
     *
     * @return array{debt: ?StaffDebt, summary: array{released:int, merma:int, charged:int}}
     */
    public function cancel(Order $order, User $actor, Business $business, ?string $reason, ?int $responsibleId, bool $waive, bool $isAdmin): array
    {
        Order::lockForUpdate()->findOrFail($order->id);
        $order->refresh();
        abort_unless($order->status === 'open', 422, 'La orden ya está cerrada.');
        $fired = $order->items()->whereNotNull('fired_at')->lockForUpdate()->get();
        $debt = null;
        $summary = ['released' => 0, 'merma' => 0, 'charged' => 0];

        $free = $fired->filter(fn ($i) => in_array($i->kitchen_status, ['draft', 'pending'], true));
        $prepLoss = $fired->filter(fn ($i) => in_array($i->kitchen_status, ['preparing', 'ready'], true));
        $charged = $fired->reject(fn ($i) => in_array($i->kitchen_status, ['draft', 'pending', 'preparing', 'ready'], true));

        if ($fired->isNotEmpty()) {
            if (blank($reason)) {
                throw ValidationException::withMessages(['reason' => 'La orden ya fue marchada: indica el motivo de la anulación.']);
            }
            abort_if($waive && ! $isAdmin, 403, 'Solo el dueño o un administrador puede anular sin cargo.');
            $responsible = (int) ($responsibleId ?? $actor->id);
            abort_if($responsible !== (int) $actor->id && ! $isAdmin, 403, 'Solo el dueño o un administrador puede asignar a otro responsable.');
            $this->debts->assertMember($business, $responsible);

            foreach ($free as $item) {
                $this->flow->restore($item, $actor, "Orden #{$order->code} anulada antes de preparar");
                $item->save();
            }
            foreach ($prepLoss as $item) {
                if (! $item->stock_deducted) { // legacy line: take it out first so the merma is real
                    $this->flow->deduct($item, $order, $actor, 'Marcha');
                    $item->save();
                }
                $this->flow->writeOff($item, $order, $actor->id, $reason);
            }
            // legacy rows marchados by the migration backfill may not have left the inventory yet
            foreach ($charged as $item) {
                if (! $item->stock_deducted) {
                    $this->flow->deduct($item, $order, $actor, 'Marcha');
                    $item->save();
                }
            }

            if ($charged->isNotEmpty() && $waive) {
                $this->recordWaste($order, $charged, $reason, $actor->id);
            } elseif ($charged->isNotEmpty()) {
                $debt = $this->debts->open($responsible, 'cancelled_order',
                    "Orden #{$order->code} anulada después de marchar: {$reason}",
                    (float) $charged->sum('total'), [
                        'order_id' => $order->id, 'created_by' => $actor->id,
                        'details' => ['reason' => $reason, 'items' => $charged->map(fn ($i) => [
                            'product_id' => $i->product_id, 'name' => $i->name, 'quantity' => (float) $i->quantity,
                            'price' => (float) $i->price, 'total' => (float) $i->total, 'stock_deducted' => (bool) $i->stock_deducted,
                        ])->values()->all()],
                    ]);
            }
            $summary = ['released' => $free->count(), 'merma' => $prepLoss->count(), 'charged' => $charged->count()];
        }

        $outcomes = $free->mapWithKeys(fn ($i) => [$i->id => 'released'])
            ->union($prepLoss->mapWithKeys(fn ($i) => [$i->id => 'merma']))
            ->union($charged->mapWithKeys(fn ($i) => [$i->id => $waive ? 'waived' : 'charged']));
        $this->audit->cancelled($order, $actor, $fired, $outcomes->all(), $reason, $summary,
            $fired->isNotEmpty() ? $responsible : null);

        $this->credit->onCancel($order);

        $order->update([
            'status' => 'cancelled', 'cancelled_at' => now(), 'cancelled_by' => $actor->id, 'cancel_reason' => $reason,
        ]);
        $order->items()->whereNotNull('kitchen_status')->update(['kitchen_status' => 'served']);
        if ($order->table_id) {
            DiningTable::whereKey($order->table_id)->update(['status' => 'free']);
        }
        if ($order->reservation_id) {
            Reservation::whereKey($order->reservation_id)->where('status', 'seated')->update(['status' => 'completed']);
        }

        return ['debt' => $debt, 'summary' => $summary];
    }

    /** Merma of a cancelled order: the stock already left at marcha, so nothing is adjusted again. */
    private function recordWaste(Order $order, $items, string $reason, int $userId): void
    {
        foreach ($items as $item) {
            // a prepared line already consumed ingredients: those are the merma (valued at their cost)
            if (ItemIngredient::where('order_item_id', $item->id)->where('status', 'used')->exists()) {
                $this->flow->writeOff($item, $order, $userId, $reason);

                continue;
            }
            $product = $item->product_id ? Product::whereKey($item->product_id)->first(['id', 'cost', 'unit']) : null;
            $cost = (float) ($product?->cost ?? 0);
            Waste::create([
                'product_id' => $item->product_id, 'name' => $item->name, 'quantity' => $item->quantity, 'unit' => $product?->unit ?: 'u',
                'unit_cost' => $cost, 'total_cost' => round($cost * $item->quantity, 2),
                'reason' => 'cancelled_order', 'source' => 'cancelled_order', 'order_id' => $order->id,
                'stock_adjusted' => false, 'notes' => mb_substr("Orden #{$order->code}: {$reason}", 0, 190),
                'user_id' => $userId,
            ]);
        }
    }
}
