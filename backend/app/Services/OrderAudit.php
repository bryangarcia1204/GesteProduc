<?php

namespace App\Services;

use App\Models\Tenant\Customer;
use App\Models\Tenant\DiningTable;
use App\Models\Tenant\Order;
use App\Models\Tenant\OrderEvent;
use App\Models\Tenant\OrderItem;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Audit trail of orders (order_events): who edited a marchada order, who moved each line
 * through the kitchen states, who switched its recipe and why, who cancelled it and who
 * charged it. It also finds the suspicious pattern the owner/admin is warned about: a line
 * moved to "preparando"/"listo" (a cancellation then becomes merma, not the worker's debt)
 * and cancelled by the same user or shortly after.
 */
class OrderAudit
{
    /** Fields of an order whose edits are audited once it has been marchada. */
    public const AUDITED_FIELDS = ['notes', 'tab_name', 'customer_id', 'table_id', 'discount'];

    /** A cancellation this soon after the line was moved to preparing/ready is suspicious. */
    public const SUSPICIOUS_WINDOW_MINUTES = 10;

    /** Kitchen states of a line that is still on the kitchen screen. */
    private const ACTIVE_KITCHEN = ['pending', 'preparing', 'ready'];

    /**
     * @param  array<string, mixed>  $data
     */
    public function log(Order $order, ?User $user, string $type, ?string $from = null, ?string $to = null,
        array $data = [], ?string $reason = null, ?OrderItem $item = null): OrderEvent
    {
        return OrderEvent::create([
            'order_id' => $order->id, 'order_item_id' => $item?->id, 'user_id' => $user?->id,
            'type' => $type, 'from' => $from, 'to' => $to, 'data' => $data ?: null,
            'reason' => $reason !== null ? mb_substr($reason, 0, 190) : null,
        ]);
    }

    /**
     * Call right before saving an edited order: stamps updated_by and, when the order was already
     * marchada, logs each audited field that changed (old → new, with readable labels).
     */
    public function recordEdits(Order $order, User $user): void
    {
        $changed = array_intersect_key($order->getDirty(), array_flip(self::AUDITED_FIELDS));
        if (! $changed) {
            return;
        }
        $order->updated_by = $user->id;
        if (! $order->fired_at) {
            return;
        }

        foreach (array_keys($changed) as $field) {
            $old = $order->getOriginal($field);
            $new = $order->getAttribute($field);
            $this->log($order, $user, 'edit', $this->label($field, $old), $this->label($field, $new), [
                'field' => $field, 'old' => $old, 'new' => $new,
            ]);
        }
    }

    /** Marcha: the lines that left for the kitchen / the customer. */
    public function fired(Order $order, User $user, Collection $items): void
    {
        if ($items->isEmpty()) {
            return;
        }
        $this->log($order, $user, 'fired', data: ['items' => $items->map(fn (OrderItem $i) => [
            'id' => $i->id, 'name' => $i->name, 'quantity' => (float) $i->quantity, 'kitchen_status' => $i->kitchen_status,
        ])->values()->all()]);
    }

    /** A line changed its kitchen state (a step back by an owner/admin is flagged). */
    public function kitchenStatus(OrderItem $item, Order $order, User $user, ?string $from, string $to, bool $back = false): void
    {
        $this->log($order, $user, 'kitchen_status', $from, $to, array_filter([
            'name' => $item->name, 'quantity' => (float) $item->quantity, 'back' => $back ?: null,
        ], fn ($v) => $v !== null), item: $item);
    }

    /** The preparer switched the recipe (variation) of a line. */
    public function variation(OrderItem $item, Order $order, User $user, ?string $fromName, string $toName, ?int $fromId, int $toId, string $reason): void
    {
        $this->log($order, $user, 'variation', $fromName, $toName, [
            'name' => $item->name, 'from_recipe_id' => $fromId, 'to_recipe_id' => $toId,
        ], $reason, $item);
    }

    /**
     * Payment: the order-level event, plus the kitchen lines that become "served" because the
     * order was charged (a state change too, done by whoever charged it).
     */
    public function paid(Order $order, User $user): void
    {
        foreach ($order->items()->whereIn('kitchen_status', self::ACTIVE_KITCHEN)->get() as $item) {
            $this->kitchenStatus($item, $order, $user, $item->kitchen_status, 'served');
        }
        $this->log($order, $user, 'paid', null, $order->payment_method, [
            'total' => (float) $order->total, 'discount' => (float) $order->discount,
        ]);
    }

    /**
     * Cancellation of an order: one event per marchada line (its kitchen state when it was
     * cancelled and what happened to it) and one for the order.
     *
     * @param  array<int, string>  $outcomes  item id => released | merma | charged | waived
     * @param  array{released:int, merma:int, charged:int}  $summary
     */
    public function cancelled(Order $order, User $user, Collection $fired, array $outcomes, ?string $reason, array $summary, ?int $responsibleId): void
    {
        foreach ($fired as $item) {
            $this->log($order, $user, 'item_cancelled', $item->kitchen_status ?? 'shelf', $outcomes[$item->id] ?? 'cancelled', [
                'name' => $item->name, 'quantity' => (float) $item->quantity, 'total' => (float) $item->total,
            ], $reason, $item);
        }
        $this->log($order, $user, 'cancelled', $order->status, 'cancelled', [
            'summary' => $summary, 'responsible_id' => $responsibleId, 'total' => (float) $order->total,
        ], $reason);
    }

    /**
     * History of an order for the owner/admin, newest last, with the names of the users.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function history(Order $order): Collection
    {
        $events = OrderEvent::where('order_id', $order->id)->orderBy('id')->get();
        $names = $this->names($events->pluck('user_id'));

        return $events->map(fn (OrderEvent $e) => $e->toArray() + ['user_name' => $names[$e->user_id] ?? '—']);
    }

    /**
     * Lines moved to "preparando"/"listo" and then cancelled (they became merma instead of the
     * canceller's debt) by the same user or within the window, over the last $days days.
     * Aggregated per user who cancelled, with the cases.
     *
     * @return array{days:int, window_minutes:int, total:int, users: array<int, array<string, mixed>>}
     */
    public function suspicious(int $days = 30): array
    {
        $since = Carbon::now()->subDays($days);
        $cancels = OrderEvent::where('type', 'item_cancelled')->whereIn('from', ['preparing', 'ready'])
            ->where('created_at', '>=', $since)->whereNotNull('order_item_id')->orderBy('id')->get();

        $moves = OrderEvent::where('type', 'kitchen_status')->whereIn('to', ['preparing', 'ready'])
            ->whereIn('order_item_id', $cancels->pluck('order_item_id')->unique())->orderBy('id')->get()
            ->groupBy('order_item_id');

        $orders = Order::whereIn('id', $cancels->pluck('order_id')->unique())->pluck('code', 'id');
        $cases = collect();
        foreach ($cancels as $cancel) {
            foreach ($moves->get($cancel->order_item_id, collect()) as $move) {
                $sameUser = $move->user_id && (int) $move->user_id === (int) $cancel->user_id;
                $minutes = round($move->created_at->diffInSeconds($cancel->created_at, true) / 60, 1);
                if (! $sameUser && $minutes > self::SUSPICIOUS_WINDOW_MINUTES) {
                    continue;
                }
                $cases->push([
                    'order_id' => $cancel->order_id, 'order_code' => $orders[$cancel->order_id] ?? null,
                    'order_item_id' => $cancel->order_item_id, 'name' => $cancel->data['name'] ?? null,
                    'total' => (float) ($cancel->data['total'] ?? 0), 'state' => $move->to,
                    'moved_by' => $move->user_id, 'moved_at' => $move->created_at, 'cancelled_by' => $cancel->user_id,
                    'cancelled_at' => $cancel->created_at, 'minutes' => $minutes, 'same_user' => $sameUser,
                    'reason' => $cancel->reason,
                ]);
                break; // one case per cancelled line
            }
        }

        $names = $this->names($cases->pluck('moved_by')->merge($cases->pluck('cancelled_by')));
        $cases = $cases->map(fn ($c) => $c + [
            'moved_by_name' => $names[$c['moved_by']] ?? '—', 'cancelled_by_name' => $names[$c['cancelled_by']] ?? '—',
        ]);

        $users = $cases->groupBy('cancelled_by')->map(fn (Collection $g, $uid) => [
            'user_id' => (int) $uid, 'name' => $names[$uid] ?? '—', 'count' => $g->count(),
            'same_user' => $g->where('same_user', true)->count(), 'total' => round($g->sum('total'), 2),
            'cases' => $g->sortByDesc('cancelled_at')->values()->all(),
        ])->sortByDesc('count')->values()->all();

        return ['days' => $days, 'window_minutes' => self::SUSPICIOUS_WINDOW_MINUTES, 'total' => $cases->count(), 'users' => $users];
    }

    /** Readable value of an audited field (names instead of ids). */
    private function label(string $field, mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return match ($field) {
            'customer_id' => Customer::whereKey($value)->value('name') ?? "#{$value}",
            'table_id' => DiningTable::whereKey($value)->value('name') ?? "#{$value}",
            'discount' => number_format((float) $value, 2, '.', ''),
            default => mb_substr((string) $value, 0, 250),
        };
    }

    /** @return Collection<int, string> central user id => name */
    private function names(Collection $ids): Collection
    {
        $ids = $ids->filter()->unique()->values();

        return $ids->isEmpty() ? collect() : User::whereIn('id', $ids)->pluck('name', 'id');
    }
}
