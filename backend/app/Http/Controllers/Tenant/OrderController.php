<?php

namespace App\Http\Controllers\Tenant;

use App\Models\Business;
use App\Models\Tenant\Customer;
use App\Models\Tenant\DiningTable;
use App\Models\Tenant\Order;
use App\Models\Tenant\OrderItem;
use App\Models\Tenant\Product;
use App\Models\Tenant\Reservation;
use App\Services\CreditService;
use App\Services\OrderAudit;
use App\Services\OrderCancellation;
use App\Services\OrderFlow;
use App\Services\StaffDebts;
use App\Services\TableAvailability;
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
    private const RELATIONS = ['items', 'table:id,name,area', 'customer:id,name,balance,credit_limit,fund'];

    public function __construct(
        private OrderFlow $flow,
        private StaffDebts $debts,
        private OrderCancellation $cancellation,
        private CreditService $credit,
        private TableAvailability $availability,
    ) {}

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
            'items.*.quantity' => 'required|numeric|gt:0|max:10000',
            'items.*.notes' => 'nullable|string|max:190',
            'pay' => 'nullable|array',
            'fire' => 'boolean',
            'reservation_id' => 'nullable|integer',
            'force_reservation' => 'boolean',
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
                $this->flow->fire($order, $request->user(), confirmShortage: $request->boolean('confirm_shortage'));
            }

            return $order;
        });

        return response()->json($order->load(self::RELATIONS), 201);
    }

    private function createOrder(array $data, Business $business, Request $request): Order
    {
        if ($data['type'] === 'table') {
            $table = DiningTable::lockForUpdate()->findOrFail($data['table_id']);
            $this->availability->assertInService($table);
            if (Order::where('table_id', $table->id)->where('status', 'open')->exists()) {
                throw ValidationException::withMessages(['table_id' => 'La mesa ya tiene una orden abierta.']);
            }
            $reservation = $this->seatOrHold($table->id, $data['reservation_id'] ?? null, ! empty($data['force_reservation']) && $this->isAdmin($request));
            $data['reservation_id'] = $reservation?->id;
            $table->update(['status' => 'occupied']);
        }

        $order = Order::create([
            'type' => $data['type'],
            'table_id' => $data['type'] === 'table' ? $data['table_id'] : null,
            'tab_name' => $data['tab_name'] ?? null,
            'customer_id' => $this->validCustomerId($business, $data['customer_id'] ?? null),
            'notes' => $data['notes'] ?? null,
            'user_id' => $request->user()->id,
            'reservation_id' => $data['type'] === 'table' ? ($data['reservation_id'] ?? null) : null,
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
                $this->availability->assertInService($target);
                if (Order::where('table_id', $target->id)->where('status', 'open')->exists()) {
                    throw ValidationException::withMessages(['table_id' => 'La mesa destino está ocupada.']);
                }
                if ($order->reservation_id) { // the party moves with its reservation
                    abort_if($this->availability->conflict($target->id, Reservation::findOrFail($order->reservation_id)->reserved_at, $order->reservation_id), 422, 'La mesa destino está reservada a esa hora.');
                    Reservation::whereKey($order->reservation_id)->update(['table_id' => $target->id]);
                } else {
                    $this->seatOrHold($target->id, null, $this->isAdmin($request));
                }
                DiningTable::whereKey($order->table_id)->update(['status' => 'free']);
                $target->update(['status' => 'occupied']);
                $order->table_id = $target->id;
            }
            if (array_key_exists('customer_id', $data)) {
                abort_if($order->on_credit && (int) $data['customer_id'] !== (int) $order->customer_id, 422,
                    'Este pedido ya es deuda del cliente: no se puede cambiar de cliente.');
                $order->customer_id = $this->validCustomerId($business, $data['customer_id']);
            }
            foreach (['discount', 'notes', 'tab_name'] as $f) {
                if (array_key_exists($f, $data)) {
                    $order->{$f} = $data[$f] ?? ($f === 'discount' ? 0 : null);
                }
            }
            app(OrderAudit::class)->recordEdits($order, $request->user()); // updated_by + history once marchada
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
            'items.*.quantity' => 'required|numeric|gt:0|max:10000',
            'items.*.notes' => 'nullable|string|max:190',
            'fire' => 'boolean',
        ]);

        $order = $this->tenantDb()->transaction(function () use ($id, $data, $business, $request) {
            $order = $this->lockedOpenOrder($id);
            $this->addItemsTo($order, $data['items'], $business);
            if (! empty($data['fire'])) {
                $this->flow->fire($order, $request->user(), confirmShortage: $request->boolean('confirm_shortage'));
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
            $fired = $this->flow->fire($order, $request->user(), confirmShortage: $request->boolean('confirm_shortage'));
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
            'quantity' => 'sometimes|numeric|gt:0|max:10000',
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
            $methods[] = 'credit'; // a crédito (fund first, then debt within the limit)
            $methods[] = 'fund';   // saldo a favor of the customer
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
                abort_if($order->on_credit && (int) $data['customer_id'] !== (int) $order->customer_id, 422,
                    'Este pedido ya es deuda del cliente: no se puede cambiar de cliente.');
                $order->customer_id = $this->validCustomerId($business, $data['customer_id']);
            }
            app(OrderAudit::class)->recordEdits($order, $request->user());
            $order->recalculate();

            // the customer's side: debt of a marchada order, fund (saldo a favor) and credit. What is left
            // is the money the register must receive (the part paid with the fund never goes through it).
            $moneyDue = $this->credit->settle($order, $data['payment_method'], (float) $order->total);

            if ($data['payment_method'] === 'cash') {
                $received = $data['amount_received'] ?? $moneyDue;
                if ($received + 0.0001 < $moneyDue) {
                    throw ValidationException::withMessages(['amount_received' => 'El monto recibido es menor al total.']);
                }
                $order->amount_received = $received;
            }

            // what was marchado already left the inventory; a direct sale leaves it now
            // (missing ingredients must be confirmed, as when marchando)
            $this->flow->guardShortages($order, $order->items, $request->user(), $request->boolean('confirm_shortage'));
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
            app(OrderAudit::class)->paid($order, $request->user());
            $order->items()->whereIn('kitchen_status', ['draft', 'pending', 'preparing', 'ready'])->update(['kitchen_status' => 'served']);

            if ($order->table_id) {
                DiningTable::whereKey($order->table_id)->update(['status' => 'free']);
            }
            if ($order->reservation_id) {
                Reservation::whereKey($order->reservation_id)->where('status', 'seated')->update(['status' => 'completed']);
            }

            return $order;
        });

        return $order->load(self::RELATIONS);
    }

    /**
     * Cancel an open order (see OrderCancellation for who pays for what was marchado).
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

        $result = null;
        $order = $this->tenantDb()->transaction(function () use ($id, $data, $business, $actor, $isAdmin, &$result) {
            $order = Order::lockForUpdate()->findOrFail($id);
            abort_unless($order->status === 'open', 422, 'La orden ya está cerrada.');
            $result = $this->cancellation->cancel($order, $actor, $business, $data['reason'] ?? null,
                isset($data['responsible_user_id']) ? (int) $data['responsible_user_id'] : null, ! empty($data['waive']), $isAdmin);

            return $order;
        });

        return array_merge($order->load(self::RELATIONS)->toArray(), ['debt' => $result['debt'], 'summary' => $result['summary']]);
    }

    // ---------------------------------------------------------------------

    private function addItemsTo(Order $order, array $items, Business $business): void
    {
        $usesKitchen = $business->hasModule('kitchen');

        foreach ($items as $row) {
            $product = Product::where('active', true)->where('is_ingredient', false)->find($row['product_id']);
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

    private function isAdmin(Request $request): bool
    {
        return in_array($request->attributes->get('role'), ['owner', 'admin'], true);
    }

    /**
     * Opening a table: either it seats a reservation (reservation_id) or the table must not be held by one.
     * An owner/admin may force it.
     */
    private function seatOrHold(int $tableId, ?int $reservationId, bool $force): ?Reservation
    {
        if ($reservationId) {
            if (! $this->availability->enabled()) {
                throw ValidationException::withMessages(['reservation_id' => 'Este negocio no tiene reservaciones.']);
            }
            $r = Reservation::lockForUpdate()->findOrFail($reservationId);
            if (! in_array($r->status, ['pending', 'confirmed'], true) || ($r->table_id && (int) $r->table_id !== $tableId)) {
                throw ValidationException::withMessages(['reservation_id' => 'Esa reservación no se puede sentar en esta mesa.']);
            }
            $r->update(['status' => 'seated', 'table_id' => $tableId]);

            return $r;
        }

        $holding = $this->availability->blocking($tableId);
        if ($holding && ! $force) {
            throw ValidationException::withMessages(['table_id' => 'La mesa está reservada para '.$this->availability->describe($holding)
                .'. Siéntalos desde Reservaciones o usa otra mesa.']);
        }

        return null;
    }

    /** Order row locked for the rest of the transaction, re-checked as open. */
    private function lockedOpenOrder(int $id): Order
    {
        $order = Order::lockForUpdate()->findOrFail($id);
        abort_unless($order->status === 'open', 422, 'La orden ya está cerrada.');

        return $order;
    }

    /**
     * A discount can hide a marchado sale (the product left, the money never comes), so only an
     * owner/admin may give one. A worker can keep the discount that an admin already applied.
     */
    private function assertDiscountAllowed(Request $request, Order $order, float $discount): void
    {
        if (in_array($request->attributes->get('role'), ['owner', 'admin'], true)) {
            return;
        }
        if (abs($discount - (float) $order->discount) > 0.004) {
            throw ValidationException::withMessages(['discount' => 'Solo el dueño o un administrador puede aplicar descuentos.']);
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
