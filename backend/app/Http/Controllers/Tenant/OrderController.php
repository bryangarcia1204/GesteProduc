<?php

namespace App\Http\Controllers\Tenant;

use App\Models\Business;
use App\Models\Tenant\Customer;
use App\Models\Tenant\DiningTable;
use App\Models\Tenant\Order;
use App\Models\Tenant\OrderItem;
use App\Models\Tenant\Product;
use App\Models\Tenant\StockMovement;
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
        ]);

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

        $order = $this->tenantDb()->transaction(fn () => $this->createOrder($data, $business, $request));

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
        $order = $this->openOrder($id);
        $data = $request->validate([
            'discount' => 'nullable|numeric|min:0',
            'notes' => 'nullable|string|max:500',
            'tab_name' => 'nullable|string|max:80',
            'customer_id' => 'nullable|integer',
            'table_id' => 'nullable|integer',
        ]);

        return $this->tenantDb()->transaction(function () use ($order, $data, $business) {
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
        $order = $this->openOrder($id);
        $data = $request->validate([
            'items' => 'required|array|min:1',
            'items.*.product_id' => 'required|integer',
            'items.*.quantity' => 'required|numeric|gt:0',
            'items.*.notes' => 'nullable|string|max:190',
        ]);

        $this->tenantDb()->transaction(fn () => $this->addItemsTo($order, $data['items'], $business));

        return $order->load(self::RELATIONS);
    }

    public function updateItem(Request $request, $business, int $id, int $itemId)
    {
        $order = $this->openOrder($id);
        $item = $order->items()->findOrFail($itemId);
        $data = $request->validate([
            'quantity' => 'sometimes|numeric|gt:0',
            'notes' => 'nullable|string|max:190',
        ]);
        $item->fill($data);
        $item->total = round($item->price * $item->quantity, 2);
        $item->save();
        $order->recalculate();

        return $order->load(self::RELATIONS);
    }

    public function removeItem($business, int $id, int $itemId)
    {
        $order = $this->openOrder($id);
        $order->items()->findOrFail($itemId)->delete();
        $order->recalculate();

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

            // deduct inventory
            foreach ($order->items as $item) {
                if (! $item->product_id) {
                    continue;
                }
                $product = Product::lockForUpdate()->find($item->product_id);
                if ($product && $product->track_stock) {
                    $product->stock = $product->stock - $item->quantity;
                    $product->save();
                    StockMovement::create([
                        'product_id' => $product->id, 'type' => 'sale', 'quantity' => -$item->quantity,
                        'stock_after' => $product->stock, 'reason' => 'Venta #'.$order->code,
                        'user_id' => $request->user()->id,
                    ]);
                }
            }

            $order->payment_method = $data['payment_method'];
            $order->status = 'paid';
            $order->paid_at = now();
            $order->cash_session_id = $session->id;
            $order->save();

            // pending kitchen items are considered served once paid
            $order->items()->whereIn('kitchen_status', ['pending', 'preparing', 'ready'])->update(['kitchen_status' => 'served']);

            if ($order->table_id) {
                DiningTable::whereKey($order->table_id)->update(['status' => 'free']);
            }

            return $order;
        });

        return $order->load(self::RELATIONS);
    }

    public function cancel($business, int $id)
    {
        $order = $this->openOrder($id);
        $this->tenantDb()->transaction(function () use ($order) {
            $order->update(['status' => 'cancelled']);
            $order->items()->whereNotNull('kitchen_status')->update(['kitchen_status' => 'served']);
            if ($order->table_id) {
                DiningTable::whereKey($order->table_id)->update(['status' => 'free']);
            }
        });

        return $order->load(self::RELATIONS);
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

            // merge with an identical line that has not been sent to the kitchen yet
            $existing = $toKitchen ? null : $order->items()
                ->where('product_id', $product->id)
                ->where('notes', $notes)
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
                'kitchen_status' => $toKitchen ? 'pending' : null,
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

    private function openOrder(int $id): Order
    {
        $order = Order::findOrFail($id);
        abort_unless($order->status === 'open', 422, 'La orden ya está cerrada.');

        return $order;
    }
}
