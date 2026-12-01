<?php

namespace App\Http\Controllers\Tenant;

use App\Models\Tenant\CashMovement;
use App\Models\Tenant\Customer;
use App\Models\Tenant\CustomerPayment;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Customers with credit accounts ("fiado"). */
class CustomerController extends TenantController
{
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

        return [
            'customer' => $customer,
            'orders' => $customer->orders()->where('status', 'paid')->latest()->limit(50)->get(),
            'payments' => $customer->payments()->latest()->limit(50)->get(),
        ];
    }

    public function store(Request $request)
    {
        return response()->json(Customer::create($this->validated($request)), 201);
    }

    public function update(Request $request, $business, int $id)
    {
        $c = Customer::findOrFail($id);
        $c->update($this->validated($request));

        return $c;
    }

    public function destroy($business, int $id)
    {
        $c = Customer::findOrFail($id);
        abort_if($c->balance > 0, 422, 'El cliente tiene deuda pendiente.');
        $c->delete();

        return response()->noContent();
    }

    /** Register a payment towards the customer's debt. */
    public function pay(Request $request, $business, int $id)
    {
        $data = $request->validate([
            'amount' => 'required|numeric|gt:0',
            'method' => ['required', Rule::in(['cash', 'card', 'transfer'])],
            'notes' => 'nullable|string|max:190',
        ]);

        return $this->tenantDb()->transaction(function () use ($id, $data) {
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
                    'amount' => $data['amount'], 'reason' => 'Abono de '.$customer->name,
                ]);
            }

            CustomerPayment::create(['customer_id' => $customer->id] + $data);
            $customer->decrement('balance', $data['amount']);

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
