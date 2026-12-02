<?php

namespace App\Http\Controllers\Tenant;

use App\Models\Tenant\CashMovement;
use App\Models\Tenant\Customer;
use App\Models\Tenant\CustomerFundMovement;
use App\Models\Tenant\CustomerPayment;
use App\Models\Tenant\Order;
use App\Services\CreditService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Customers with credit accounts ("fiado"). */
class CustomerController extends TenantController
{
    public function __construct(private CreditService $credit) {}

    public function index(Request $request)
    {
        $q = Customer::orderBy('name');
        if ($request->filled('search')) {
            $s = '%'.$request->string('search').'%';
            $q->where(fn ($w) => $w->where('name', 'like', $s)->orWhere('phone', 'like', $s)->orWhere('document', 'like', $s));
        }
        if ($request->boolean('with_debt')) {
            $q->where('balance', '>', 0);
        }

        return $q->get();
    }

    public function show($business, int $id)
    {
        $customer = Customer::findOrFail($id);
        // what is owed order by order (remaining, paid, state): abonos can target a specific order
        $debts = $this->credit->orderDebts($customer)->keyBy('order_id');
        $withDebt = fn ($orders) => $orders->map(fn ($o) => $o->toArray() + ['debt' => $debts->get($o->id)])->values();
        $payments = $customer->payments()->with('allocations')->latest()->limit(50)->get();
        $codes = Order::whereIn('id', $payments->flatMap(fn ($p) => $p->allocations->pluck('order_id'))->unique())->pluck('code', 'id');

        return [
            'customer' => $customer,
            'orders' => $customer->orders()->where('status', 'paid')->latest()->limit(50)->get(),
            'payments' => $payments->map(fn ($p) => $p->toArray() + [
                'applied_to' => $p->allocations->map(fn ($a) => ['order_id' => $a->order_id, 'code' => $codes[$a->order_id] ?? null, 'amount' => $a->amount])->values(),
            ])->values(),
            // products the customer already took and has not paid yet (marchada orders) + what was sold on credit
            'open_orders' => $withDebt($customer->orders()->with('items')->where('status', 'open')->where('on_credit', true)->orderBy('id')->get()),
            'fund_movements' => $customer->fundMovements()->latest()->limit(30)->get(),
            'credit_orders' => $withDebt($customer->orders()->with('items')->where('status', 'paid')->where('payment_method', 'credit')->latest()->limit(30)->get()),
            // every order that still owes something, oldest first (the order an abono without a choice pays)
            'debt_orders' => $debts->filter(fn ($d) => $d['remaining'] > 0.004)->values(),
        ];
    }

    public function store(Request $request)
    {
        return response()->json(Customer::create($this->validated($request)), 201);
    }

    public function update(Request $request, $business, int $id)
    {
        $c = Customer::findOrFail($id);
        $data = $this->validated($request);
        abort_if(($data['credit_limit'] ?? 0) > 0 && $data['credit_limit'] < $c->balance, 422, 'El nuevo límite es menor que lo que el cliente debe hoy.');
        $c->update($data);

        return $c;
    }

    public function destroy($business, int $id)
    {
        $c = Customer::findOrFail($id);
        abort_if($c->balance > 0, 422, 'El cliente tiene deuda pendiente.');
        abort_if($c->fund > 0, 422, 'El cliente tiene saldo a favor: devuélvelo antes de eliminarlo.');
        $c->delete();

        return response()->noContent();
    }

    /**
     * Register a payment (abono) towards the customer's debt. It may target specific credit orders
     * (order_ids); otherwise it pays the oldest orders first.
     */
    public function pay(Request $request, $business, int $id)
    {
        $data = $request->validate([
            'amount' => 'required|numeric|gt:0',
            'method' => ['required', Rule::in(['cash', 'card', 'transfer'])],
            'notes' => 'nullable|string|max:190',
            'order_ids' => 'nullable|array|max:100',
            'order_ids.*' => 'integer',
        ]);
        $orderIds = $data['order_ids'] ?? [];
        unset($data['order_ids']);
        $data['amount'] = round((float) $data['amount'], 2);

        return $this->tenantDb()->transaction(function () use ($request, $id, $data, $orderIds) {
            // same lock order as cobrar / marchar / anular (order first, then customer): no deadlock with them
            Order::where('customer_id', $id)->where('status', 'open')->where('on_credit', true)
                ->orderBy('id')->lockForUpdate()->pluck('id');
            $customer = Customer::lockForUpdate()->findOrFail($id);
            if ($data['amount'] > $customer->balance + 0.0001) {
                throw ValidationException::withMessages(['amount' => 'El abono supera la deuda.']);
            }

            if ($data['method'] === 'cash') {
                $session = $this->openCashSession();
                if (! $session) {
                    throw ValidationException::withMessages(['cash' => 'Abre la caja para recibir efectivo.']);
                }
                CashMovement::create([
                    'cash_session_id' => $session->id, 'type' => 'in',
                    'amount' => $data['amount'], 'reason' => 'Abono de '.$customer->name, 'user_id' => $request->user()->id,
                ]);
            }

            $payment = CustomerPayment::create(['customer_id' => $customer->id, 'user_id' => $request->user()->id] + $data);
            $this->credit->allocatePayment($customer, $payment, $data['amount'], $orderIds);
            $customer->update(['balance' => max(0, round($customer->balance - $data['amount'], 2))]);

            return $customer->fresh();
        });
    }

    /**
     * The owner/admin assigns money to the customer's fund (deposit) or gives it back (withdraw).
     * Cash goes through the open register; card / transfer do not.
     */
    public function fund(Request $request, $business, int $id)
    {
        $data = $request->validate([
            'type' => ['required', Rule::in(['deposit', 'withdraw'])],
            'amount' => 'required|numeric|min:0.01|max:100000000',
            'method' => ['required', Rule::in(['cash', 'card', 'transfer'])],
            'notes' => [Rule::requiredIf($request->input('method') !== 'cash'), 'nullable', 'string', 'max:190'],
        ], ['notes.required' => 'Indica la referencia del pago (número de operación o comprobante).']);

        return $this->tenantDb()->transaction(function () use ($id, $data, $request) {
            $customer = Customer::lockForUpdate()->findOrFail($id);
            $amount = round((float) $data['amount'], 2);
            $deposit = $data['type'] === 'deposit';
            if (! $deposit && $amount > $customer->fund + 0.004) {
                throw ValidationException::withMessages(['amount' => 'El cliente solo tiene '.number_format($customer->fund, 2).' a favor.']);
            }

            if ($data['method'] === 'cash') {
                $session = $this->openCashSession();
                if (! $session) {
                    throw ValidationException::withMessages(['cash' => 'Abre la caja para mover efectivo.']);
                }
                CashMovement::create([
                    'cash_session_id' => $session->id, 'type' => $deposit ? 'in' : 'out', 'amount' => $amount,
                    'reason' => ($deposit ? 'Fondo de ' : 'Devolución de fondo a ').$customer->name,
                ]);
            }

            CustomerFundMovement::create([
                'customer_id' => $customer->id, 'type' => $data['type'], 'amount' => $amount, 'method' => $data['method'],
                'user_id' => $request->user()->id, 'notes' => $data['notes'] ?? null,
            ]);
            $customer->update(['fund' => round($customer->fund + ($deposit ? $amount : -$amount), 2)]);

            return $customer->fresh();
        });
    }

    private function validated(Request $request): array
    {
        return $request->validate([
            'name' => 'required|string|max:120',
            'phone' => 'nullable|string|max:40',
            'email' => 'nullable|email|max:190',
            'document' => 'nullable|string|max:40',
            'credit_limit' => 'nullable|numeric|min:0',
        ]);
    }
}
