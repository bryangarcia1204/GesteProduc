<?php

namespace App\Http\Controllers\Tenant;

use App\Models\Business;
use App\Models\Tenant\Customer;
use App\Models\Tenant\DiningTable;
use App\Models\Tenant\Order;
use App\Models\Tenant\OrderItem;
use App\Models\Tenant\Product;
use App\Models\Tenant\StockMovement;
use App\Models\Tenant\Waste;
use App\Services\OrderFlow;
use App\Services\StaffDebts;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * One order model covers every business type:
 *  - counter : quick sale (POS) — usually created and paid in one request
 *  - table   : restaurant/cafe/bar table (requires "tables")
 *  - tab     : open tab by customer name (requires "tabs")
 *  - delivery: to-go / delivery
 */
class OrderController extends TenantController
{
    private const RELATIONS = ['items', 'table:id,name,area', 'customer:id,name,balance,credit_limit'];

    public function __construct(private OrderFlow $flow, private StaffDebts $debts) {}

    public function index(Request $request)
    {
        $q = Order::with(self::RELATIONS)->latest();

        if ($request->filled('status')) {
            $q->where('status', $request->string('status'));
        }
        if ($request->filled('type')) {
            $q->where('type', $request->string('type'));
        }
        if ($request->filled('date')) {
            $q->whereDate('created_at', $request->string('date'));
        }

        return $q->limit($request->integer('limit', 100))->get();
    }

    public function show($business, int $id)
    {
        return Order::with(self::RELATIONS)->findOrFail($id);
    }

    public function store(Request $request)
    {
        $business = $this->business($request);
        $data = $request->validate([
            'type' => ['required', Rule::in($this->allowedTypes($business))],
            'table_id' => 'nullable|required_if:type,table|integer',
            'tab_name' => 'nullable|required_if:type,tab|string|max:80',
            'customer_id' => 'nullable|integer',
            'notes' => 'nullable|string|max:500',
            'items' => 'array',
            'items.*.product_id' => 'required|integer',
            'items.*.quantity' => 'required|numeric|gt:0',
            'items.*.notes' => 'nullable|string|max:190',
            'pay' => 'nullable|array',
            'fire' => 'boolean',
        ]);

        // taking money is for the cash roles only (same rule as orders/{id}/pay)
        abort_if(! empty($data['pay']) && ! in_array($request->attributes->get('role'), ['owner', 'admin', 'cajero'], true), 403,
            'No tienes permiso para cobrar.');

        if (! empty($data['pay']) && ! $this->openCashSession()) {
            throw ValidationException::withMessages(['cash' => 'Debes abrir la caja antes de cobrar.']);
        }

        // create + pay in one atomic step: a failed payment leaves no open order behind
        if (! empty($data['pay'])) {
            return $this->tenantDb()->transaction(function () use ($data, $business, $request) {
                $order = $this->createOrder($data, $business, $request);
                $request->merge($data['pay']);

                return response()->json($this->pay($request, $business, $order->id), 201);
            });
        }

        $order = $this->tenantDb()->transaction(function () use ($data, $business, $request) {
            $order = $this->createOrder($data, $business, $request);
            if (! empty($data['fire'])) {
                $this->flow->fire($order, $request->user());
            }

            return $order;
        });

        return response()->json($order->load(self::RELATIONS), 201);
    }

    private function createOrder(array $data, Business $business, Request $request): Order
    {
        if ($data['type'] === 'table') {
            $table = DiningTable::lockForUpdate()->findOrFail($data['table_id']);
            if (Order::where('table_id', $table->id)->where('status', 'open')->exists()) {
                throw ValidationException::withMessages(['table_id' => 'La mesa ya tiene una orden abierta.']);
            }
            $table->update(['status' => 'occupied']);
        }

        $order = Order::create([
            'type' => $data['type'],
            'table_id' => $data['type'] === 'table' ? $data['table_id'] : null,
            'tab_name' => $data['tab_name'] ?? null,
            'customer_id' => $this->validCustomerId($business, $data['customer_id'] ?? null),
            'notes' => $data['notes'] ?? null,
            'user_id' => $request->user()->id,
        ]);
        $order->update(['code' => str_pad((string) $this->nextOrderNumber(), 5, '0', STR_PAD_LEFT)]);

        $this->addItemsTo($order, $data['items'] ?? [], $business);

        return $order;
    }

    public function update(Request $request, $business, int $id)
    {
        $business = $this->business($request);
        $data = $request->validate([
            'discount' => 'nullable|numeric|min:0',
            'notes' => 'nullable|string|max:500',
            'tab_name' => 'nullable|string|max:80',
            'customer_id' => 'nullable|integer',
            'table_id' => 'nullable|integer',
        ]);

        return $this->tenantDb()->transaction(function () use ($id, $request, $data, $business) {
            $order = $this->lockedOpenOrder($id);
            if (array_key_exists('discount', $data)) {
                $this->assertDiscountAllowed($request, $order, (float) ($data['discount'] ?? 0));
                $order->discount_by = $request->user()->id;
            }
            // move to another table
            if (! empty($data['table_id']) && $order->type === 'table' && $data['table_id'] != $order->table_id) {
                $target = DiningTable::lockForUpdate()->findOrFail($data['table_id']);
                if (Order::where('table_id', $target->id)->where('status', 'open')->exists()) {
                    throw ValidationException::withMessages(['table_id' => 'La mesa destino está ocupada.']);
                }
                DiningTable::whereKey($order->table_id)->update(['status' => 'free']);
                $target->update(['status' => 'occupied']);
                $order->table_id = $target->id;
            }
            if (array_key_exists('customer_id', $data)) {
                $order->customer_id = $this->validCustomerId($business, $data['customer_id']);
            }
            foreach (['discount', 'notes', 'tab_name'] as $f) {
                if (array_key_exists($f, $data)) {
                    $order->{$f} = $data[$f] ?? ($f === 'discount' ? 0 : null);
                }
            }
            $order->save();
            $order->recalculate();

            return $order->load(self::RELATIONS);
        });
    }

    public function addItems(Request $request, $business, int $id)
    {
        $business = $this->business($request);
        $data = $request->validate([
            'items' => 'required|array|min:1',
            'items.*.product_id' => 'required|integer',
            'items.*.quantity' => 'required|numeric|gt:0',
            'items.*.notes' => 'nullable|string|max:190',
            'fire' => 'boolean',
        ]);

        $order = $this->tenantDb()->transaction(function () use ($id, $data, $business, $request) {
            $order = $this->lockedOpenOrder($id);
            $this->addItemsTo($order, $data['items'], $business);
            if (! empty($data['fire'])) {
                $this->flow->fire($order, $request->user());
            }

            return $order;
        });

        return $order->load(self::RELATIONS);
    }

    /** Marchar: send what is pending to the preparer / hand it to the customer, and take it out of the inventory. */
    public function fire(Request $request, $business, int $id)
    {
        $order = $this->tenantDb()->transaction(function () use ($request, $id) {
            $order = Order::lockForUpdate()->findOrFail($id);
            abort_unless($order->status === 'open', 422, 'La orden ya está cerrada.');
            $fired = $this->flow->fire($order, $request->user());
            if ($fired === 0) {
                throw ValidationException::withMessages(['order' => 'No hay productos por marchar.']);
            }

            return $order;
        });

        return $order->load(self::RELATIONS);
    }

    public function updateItem(Request $request, $business, int $id, int $itemId)
    {
        $data = $request->validate([
            'quantity' => 'sometimes|numeric|gt:0',
            'notes' => 'nullable|string|max:190',
        ]);

        $order = $this->tenantDb()->transaction(function () use ($id, $itemId, $data) {
            $order = $this->lockedOpenOrder($id);
            $item = $order->items()->findOrFail($itemId);
            $this->assertNotFired($item);
            $item->fill($data);
            $item->total = round($item->price * $item->quantity, 2);
            $item->save();
            $order->recalculate();

            return $order;
        });

        return $order->load(self::RELATIONS);
    }

    public function removeItem($business, int $id, int $itemId)
    {
        $order = $this->tenantDb()->transaction(function () use ($id, $itemId) {
            $order = $this->lockedOpenOrder($id);
            $item = $order->items()->findOrFail($itemId);
            $this->assertNotFired($item);
            $item->delete();
            $order->recalculate();

            return $order;
        });

        return $order->load(self::RELATIONS);
    }

    public function pay(Request $request, $business, int $id)
    {
        $business = $this->business($request);
        $methods = ['cash', 'card', 'transfer'];
        if ($business->hasModule('customers')) {
            $methods[] = 'credit';
        }

        $data = $request->validate([
            'payment_method' => ['required', Rule::in($methods)],
            'amount_received' => 'nullable|numeric|min:0',
            'discount' => 'nullable|numeric|min:0',
            'customer_id' => 'nullable|integer',
        ]);

        $order = $this->tenantDb()->transaction(function () use ($id, $data, $business, $request) {
            $order = Order::lockForUpdate()->with('items')->findOrFail($id);
            if ($order->status !== 'open') {
                throw ValidationException::withMessages(['order' => 'La orden ya fue cerrada.']);
            }
            if ($order->items->isEmpty()) {
                throw ValidationException::withMessages(['order' => 'La orden no tiene productos.']);
            }

            $session = $this->openCashSession();
            if (! $session) {
                throw ValidationException::withMessages(['cash' => 'Debes abrir la caja antes de cobrar.']);
            }

            if (isset($data['discount'])) {
                $this->assertDiscountAllowed($request, $order, (float) $data['discount']);
                if ((float) $data['discount'] !== (float) $order->discount) {
                    $order->discount_by = $request->user()->id;
                }
                $order->discount = $data['discount'];
            }
            if (! empty($data['customer_id'])) {
                $order->customer_id = $this->validCustomerId($business, $data['customer_id']);
            }
            $order->recalculate();

            if ($data['payment_method'] === 'cash') {
                $received = $data['amount_received'] ?? $order->total;
                if ($received + 0.0001 < $order->total) {
                    throw ValidationException::withMessages(['amount_received' => 'El monto recibido es menor al total.']);
                }
                $order->amount_received = $received;
            }

            if ($data['payment_method'] === 'credit') {
                if (! $order->customer_id) {
                    throw ValidationException::withMessages(['customer_id' => 'Selecciona un cliente para vender a crédito.']);
                }
                $customer = Customer::lockForUpdate()->findOrFail($order->customer_id);
                if ($customer->credit_limit > 0 && $customer->balance + $order->total > $customer->credit_limit) {
                    throw ValidationException::withMessages(['customer_id' => 'El cliente excede su límite de crédito.']);
                }
                $customer->increment('balance', $order->total);
            }

            // what was marchado already left the inventory; a direct sale leaves it now
            foreach ($order->items as $item) {
                $this->flow->deduct($item, $order, $request->user(), 'Venta');
                if (! $item->fired_at) {
                    $item->fired_at = now();
                }
                $item->save();
            }
            if (! $order->fired_at) {
                $order->fired_at = now();
            }

            $order->payment_method = $data['payment_method'];
            $order->status = 'paid';
            $order->paid_at = now();
            $order->cash_session_id = $session->id;
            $order->save();

            // kitchen items are considered served once paid
            $order->items()->whereIn('kitchen_status', ['draft', 'pending', 'preparing', 'ready'])->update(['kitchen_status' => 'served']);

            if ($order->table_id) {
                DiningTable::whereKey($order->table_id)->update(['status' => 'free']);
            }

            return $order;
        });

        return $order->load(self::RELATIONS);
    }

    /**
     * Cancel an open order.
     *  - Nothing marchado yet: it simply closes (the inventory was never touched).
     *  - Already marchado: the product was handed over, so the cancellation is a loss.
     *    The person who cancels (or the worker an owner/admin picks) gets a debt for the
     *    value of what was marchado. Only an owner/admin can mark it "waive" (not the worker's
     *    fault): then it is recorded as merma and nobody is charged.
     */
    public function cancel(Request $request, $business, int $id)
    {
        $business = $this->business($request);
        $actor = $request->user();
        $isAdmin = in_array($request->attributes->get('role'), ['owner', 'admin'], true);
        $data = $request->validate([
            'reason' => 'nullable|string|max:190',
            'responsible_user_id' => 'nullable|integer',
            'waive' => 'boolean',
        ]);

        $debt = null;
        $order = $this->tenantDb()->transaction(function () use ($id, $data, $business, $actor, $isAdmin, &$debt) {
            $order = Order::lockForUpdate()->findOrFail($id);
            abort_unless($order->status === 'open', 422, 'La orden ya está cerrada.');
            $fired = $order->items()->whereNotNull('fired_at')->get();

            if ($fired->isNotEmpty()) {
                // legacy rows marchados by the migration backfill may not have left the inventory yet
                foreach ($fired as $item) {
                    if (! $item->stock_deducted) {
                        $this->flow->deduct($item, $order, $actor, 'Marcha');
                        $item->save();
                    }
                }
                if (blank($data['reason'] ?? null)) {
                    throw ValidationException::withMessages(['reason' => 'La orden ya fue marchada: indica el motivo de la anulación.']);
                }
                abort_if(! empty($data['waive']) && ! $isAdmin, 403, 'Solo el dueño o un administrador puede anular sin cargo.');
                $responsible = (int) ($data['responsible_user_id'] ?? $actor->id);
                abort_if($responsible !== (int) $actor->id && ! $isAdmin, 403, 'Solo el dueño o un administrador puede asignar a otro responsable.');
                $this->debts->assertMember($business, $responsible);

                if (! empty($data['waive'])) {
                    $this->recordCancelledWaste($order, $fired, $data['reason'], $actor->id);
                } else {
                    $debt = $this->debts->open($responsible, 'cancelled_order',
                        "Orden #{$order->code} anulada después de marchar: {$data['reason']}",
                        (float) $fired->sum('total'), [
                            'order_id' => $order->id, 'created_by' => $actor->id,
                            'details' => ['reason' => $data['reason'], 'items' => $fired->map(fn ($i) => [
                                'product_id' => $i->product_id, 'name' => $i->name, 'quantity' => (float) $i->quantity,
                                'price' => (float) $i->price, 'total' => (float) $i->total, 'stock_deducted' => (bool) $i->stock_deducted,
                            ])->values()->all()],
                        ]);
                }
            }

            $order->update([
                'status' => 'cancelled', 'cancelled_at' => now(), 'cancelled_by' => $actor->id,
                'cancel_reason' => $data['reason'] ?? null,
            ]);
            $order->items()->whereNotNull('kitchen_status')->update(['kitchen_status' => 'served']);
            if ($order->table_id) {
                DiningTable::whereKey($order->table_id)->update(['status' => 'free']);
            }

            return $order;
        });

        return array_merge($order->load(self::RELATIONS)->toArray(), ['debt' => $debt]);
    }

    /** Merma of a cancelled order: the stock already left at marcha, so nothing is adjusted again. */
    private function recordCancelledWaste(Order $order, $items, string $reason, int $userId): void
    {
        foreach ($items as $item) {
            $cost = (float) ($item->product_id ? Product::whereKey($item->product_id)->value('cost') : 0);
            Waste::create([
                'product_id' => $item->product_id, 'name' => $item->name, 'quantity' => $item->quantity,
                'unit_cost' => $cost, 'total_cost' => round($cost * $item->quantity, 2),
                'reason' => 'cancelled_order', 'source' => 'cancelled_order', 'order_id' => $order->id,
                'stock_adjusted' => false, 'notes' => mb_substr("Orden #{$order->code}: {$reason}", 0, 190),
                'user_id' => $userId,
            ]);
        }
    }

    // ---------------------------------------------------------------------

    private function addItemsTo(Order $order, array $items, Business $business): void
    {
        $usesKitchen = $business->hasModule('kitchen');

        foreach ($items as $row) {
            $product = Product::where('active', true)->find($row['product_id']);
            if (! $product) {
                throw ValidationException::withMessages(['items' => 'Producto no disponible: '.$row['product_id']]);
            }

            $notes = $row['notes'] ?? null;
            $toKitchen = $usesKitchen && $product->send_to_kitchen;

            // merge with an identical line that has not been marchado yet
            $existing = $toKitchen ? null : $order->items()
                ->where('product_id', $product->id)
                ->where('notes', $notes)
                ->whereNull('fired_at')
                ->first();

            if ($existing) {
                $existing->quantity += $row['quantity'];
                $existing->total = round($existing->price * $existing->quantity, 2);
                $existing->save();
                continue;
            }

            $order->items()->create([
                'product_id' => $product->id,
                'name' => $product->name,
                'price' => $product->price,
                'quantity' => $row['quantity'],
                'total' => round($product->price * $row['quantity'], 2),
                'notes' => $notes,
                'kitchen_status' => $toKitchen ? 'draft' : null, // 'pending' once marchado
            ]);
        }

        $order->recalculate();
    }

    private function allowedTypes(Business $business): array
    {
        $types = ['counter', 'delivery'];
        if ($business->hasModule('tables')) {
            $types[] = 'table';
        }
        if ($business->hasModule('tabs')) {
            $types[] = 'tab';
        }

        return $types;
    }

    private function validCustomerId(Business $business, $customerId): ?int
    {
        if (! $customerId || ! $business->hasModule('customers')) {
            return null;
        }
        Customer::findOrFail($customerId);

        return (int) $customerId;
    }

    /** Order row locked for the rest of the transaction, re-checked as open. */
    private function lockedOpenOrder(int $id): Order
    {
        $order = Order::lockForUpdate()->findOrFail($id);
        abort_unless($order->status === 'open', 422, 'La orden ya está cerrada.');

        return $order;
    }

    /**
     * A discount can hide a marchado sale (the product left, the money never comes), so
     * workers cannot wipe the whole bill: only an owner/admin may leave it at zero.
     */
    private function assertDiscountAllowed(Request $request, Order $order, float $discount): void
    {
        if (in_array($request->attributes->get('role'), ['owner', 'admin'], true)) {
            return;
        }
        $subtotal = (float) $order->items()->sum('total');
        if ($subtotal > 0 && $discount + 0.004 >= $subtotal) {
            throw ValidationException::withMessages(['discount' => 'Solo el dueño o un administrador puede dejar la cuenta en cero.']);
        }
    }

    private function assertNotFired(OrderItem $item): void
    {
        abort_if($item->fired_at, 422, 'Este producto ya fue marchado y no se puede modificar. Si hay un error, anula la orden indicando el motivo.');
    }

    private function openOrder(int $id): Order
    {
        $order = Order::findOrFail($id);
        abort_unless($order->status === 'open', 422, 'La orden ya está cerrada.');

        return $order;
    }
}
