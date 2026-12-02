<?php

namespace App\Services;

use App\Models\Business;
use App\Models\Tenant\Customer;
use App\Models\Tenant\CustomerFundMovement;
use App\Models\Tenant\CustomerPayment;
use App\Models\Tenant\CustomerPaymentAllocation;
use App\Models\Tenant\Order;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Credit ("fiado") and fund ("fondo": saldo a favor / prepago) of registered customers.
 *
 * When an order of a registered customer is marchada the customer has the products, so they are paid
 * with the customer's FUND first and what is left becomes THEIR debt right away (visible in Clientes /
 * Crédito) until the order is paid. The debt can never go beyond the credit limit set on the customer
 * (a limit of 0 means no credit at all: only the fund can pay).
 */
class CreditService
{
    /** The customer takes the newly marchado products: the fund pays first, the rest is debt. */
    public function onFire(Business $business, Order $order, float $value): void
    {
        $value = round($value, 2);
        if ($value <= 0 || ! $order->customer_id || ! $business->hasModule('customers')) {
            return;
        }

        $customer = Customer::lockForUpdate()->findOrFail($order->customer_id);
        $fundPart = min($customer->fund, $value);
        $debtPart = round($value - $fundPart, 2);
        if ($debtPart > 0) {
            $this->assertWithinLimit($customer, $debtPart);
        }

        $this->useFund($customer, $order, $fundPart);
        if ($debtPart > 0) {
            $customer->increment('balance', $debtPart);
        }
        $order->forceFill(['on_credit' => true, 'credit_amount' => round($order->credit_amount + $debtPart, 2)])->save();
    }

    /**
     * Settles the order's customer side when it is paid and returns the MONEY the register must receive.
     *  - money (cash / card / transfer): the customer's debt for this order is cleared; the part already paid
     *    with the fund is not charged again;
     *  - 'fund': the rest is taken from the fund (it must be enough);
     *  - 'credit': the rest becomes debt (fund first) within the limit.
     */
    public function settle(Order $order, string $method, float $total): float
    {
        $due = round($total - $order->fund_used, 2);
        $needsCustomer = in_array($method, ['credit', 'fund'], true);
        if (! $order->customer_id) {
            if ($needsCustomer) {
                throw ValidationException::withMessages(['customer_id' => 'Selecciona un cliente para esta forma de pago.']);
            }

            return max(0, $due);
        }

        $customer = Customer::lockForUpdate()->findOrFail($order->customer_id);

        // abonos (or fund) already paid more than the order costs now (items removed later): back to the fund
        if ($due < -0.004) {
            $this->releaseFund($customer, $order, -$due, "Excedente de la orden #{$order->code}");
            $due = 0.0;
        }

        if ($method === 'fund') {
            if ($due > 0.004) {
                if ($customer->fund + 0.004 < $due) {
                    throw ValidationException::withMessages(['payment_method' => sprintf(
                        'El saldo a favor de %s no alcanza (tiene %.2f, faltan %.2f).', $customer->name, $customer->fund, $due)]);
                }
                $this->useFund($customer, $order, $due);
            }
            $this->clearDebt($customer, $order);
            $money = 0.0;
        } elseif ($method === 'credit') {
            $extra = round($due - $order->credit_amount, 2); // already-debt part stays; this is what is new (or less)
            if ($extra > 0) {
                $fundPart = min($customer->fund, $extra);
                $debtPart = round($extra - $fundPart, 2);
                if ($debtPart > 0) {
                    $this->assertWithinLimit($customer, $debtPart);
                }
                $this->useFund($customer, $order, $fundPart);
                $customer->increment('balance', $debtPart);
            } elseif ($extra < 0) {
                $customer->update(['balance' => max(0, round($customer->balance + $extra, 2))]);
            }
            $money = 0.0;
        } else {
            $this->clearDebt($customer, $order);
            $money = max(0, $due);
        }

        $order->forceFill(['on_credit' => false, 'credit_amount' => 0])->save();

        return $money;
    }

    /** The order was cancelled: the customer does not owe it and gets their fund back (the worker answers instead). */
    public function onCancel(Order $order): void
    {
        if (! $order->customer_id || (! $order->on_credit && $order->fund_used <= 0)) {
            return;
        }
        $customer = Customer::lockForUpdate()->find($order->customer_id);
        if ($customer) {
            $customer->update(['balance' => max(0, round($customer->balance - $order->credit_amount, 2))]);
            if ($order->fund_used > 0) {
                $customer->increment('fund', $order->fund_used);
                CustomerFundMovement::create([
                    'customer_id' => $customer->id, 'type' => 'release', 'amount' => $order->fund_used, 'order_id' => $order->id,
                    'notes' => "Orden #{$order->code} anulada",
                ]);
            }
        }
        $order->forceFill(['on_credit' => false, 'credit_amount' => 0, 'fund_used' => 0])->save();
    }

    /**
     * What the customer owes order by order, oldest first: the orders still por cobrar (marchadas, their debt
     * is credit_amount) and the closed credit sales (total − fund − abonos applied to them). Abonos registered
     * before abonos were tied to orders only lowered the total balance: that difference is shown as already
     * paid on the oldest credit sales, so the orders always add up to the customer's balance.
     *
     * @return Collection<int, array{order_id:int, code:string, kind:string, created_at:mixed, paid_at:mixed, original:float, paid:float, remaining:float, state:string}>
     */
    public function orderDebts(Customer $customer): Collection
    {
        $orders = Order::where('customer_id', $customer->id)
            ->where(fn ($q) => $q->where(fn ($o) => $o->where('status', 'open')->where('on_credit', true))
                ->orWhere(fn ($p) => $p->where('status', 'paid')->where('payment_method', 'credit')))
            ->orderBy('created_at')->orderBy('id')
            ->get(['id', 'code', 'status', 'total', 'fund_used', 'credit_amount', 'created_at', 'paid_at']);
        $allocs = CustomerPaymentAllocation::whereIn('order_id', $orders->pluck('id'))->get()->groupBy('order_id');

        $rows = $orders->map(function (Order $o) use ($allocs) {
            $own = $allocs->get($o->id, collect());
            $beforePay = round((float) $own->where('stage', 'open')->sum('amount'), 2);
            $afterPay = round((float) $own->where('stage', 'paid')->sum('amount'), 2);
            if ($o->status === 'open') {
                $remaining = max(0, round((float) $o->credit_amount, 2));
                $original = round($remaining + $beforePay, 2);
            } else {
                // fund_used already includes the abonos made while the order was open
                $remaining = max(0, round((float) $o->total - (float) $o->fund_used - $afterPay, 2));
                $original = round((float) $o->total - (float) $o->fund_used + $beforePay, 2);
            }

            return [
                'order_id' => $o->id, 'code' => (string) $o->code, 'kind' => $o->status === 'open' ? 'open' : 'credit',
                'created_at' => $o->created_at, 'paid_at' => $o->paid_at,
                'original' => $original, 'paid' => round($beforePay + $afterPay, 2), 'remaining' => $remaining,
            ];
        })->all();

        // older abonos without orders: the oldest credit sales are the ones they paid
        $excess = round(array_sum(array_column($rows, 'remaining')) - $customer->balance, 2);
        foreach ($rows as &$row) {
            if ($excess <= 0.004) {
                break;
            }
            if ($row['kind'] === 'credit' && $row['remaining'] > 0) {
                $part = min($excess, $row['remaining']);
                $row['remaining'] = round($row['remaining'] - $part, 2);
                $row['paid'] = round($row['paid'] + $part, 2);
                $excess = round($excess - $part, 2);
            }
        }
        unset($row);

        return collect($rows)->map(fn ($r) => $r + [
            'state' => $r['remaining'] <= 0.004 ? 'paid' : ($r['paid'] > 0.004 ? 'partial' : 'pending'),
        ]);
    }

    /**
     * Applies an abono to the customer's credit orders: first to the chosen ones (oldest first), then FIFO
     * to the rest. On an order still por cobrar the abono counts as already paid on it (like the fund: the
     * POS only charges what is left, and a cancellation gives it back as saldo a favor). Whatever exceeds the
     * orders (old balance without orders) only lowers the balance, as before.
     *
     * @param  list<int>  $orderIds
     */
    public function allocatePayment(Customer $customer, CustomerPayment $payment, float $amount, array $orderIds = []): void
    {
        $debts = $this->orderDebts($customer)->filter(fn ($r) => $r['remaining'] > 0.004)->keyBy('order_id');
        $orderIds = array_values(array_unique(array_map('intval', $orderIds)));
        foreach ($orderIds as $id) {
            if (! $debts->has($id)) {
                throw ValidationException::withMessages(['order_ids' => 'Uno de los pedidos elegidos no es deuda pendiente de este cliente.']);
            }
        }
        $queue = $debts->filter(fn ($r) => in_array($r['order_id'], $orderIds, true))
            ->concat($debts->reject(fn ($r) => in_array($r['order_id'], $orderIds, true)));

        $left = round($amount, 2);
        foreach ($queue as $row) {
            if ($left <= 0.004) {
                break;
            }
            $part = round(min($left, $row['remaining']), 2);
            if ($row['kind'] === 'open') {
                $order = Order::lockForUpdate()->findOrFail($row['order_id']);
                // re-checked under the lock: it may have been cobrada or anulada meanwhile
                $part = $order->status === 'open' && $order->on_credit ? round(min($part, (float) $order->credit_amount), 2) : 0.0;
                if ($part <= 0) {
                    continue;
                }
                $order->forceFill([
                    'credit_amount' => round((float) $order->credit_amount - $part, 2),
                    'fund_used' => round((float) $order->fund_used + $part, 2),
                ])->save();
            }
            CustomerPaymentAllocation::create([
                'customer_payment_id' => $payment->id, 'customer_id' => $customer->id, 'order_id' => $row['order_id'],
                'amount' => $part, 'stage' => $row['kind'] === 'open' ? 'open' : 'paid',
            ]);
            $left = round($left - $part, 2);
        }
    }

    /** No credit without a limit: the debt (existing + new) may not exceed what the owner granted. */
    public function assertWithinLimit(Customer $customer, float $extra): void
    {
        if ($customer->balance + $extra > $customer->credit_limit + 0.004) {
            throw ValidationException::withMessages(['customer_id' => $customer->credit_limit <= 0
                ? sprintf('%s no tiene crédito asignado (límite 0): págale con dinero o asígnale un límite o un fondo en Clientes.', $customer->name)
                : sprintf('%s excede su límite de crédito (debe %.2f de %.2f).', $customer->name, $customer->balance, $customer->credit_limit)]);
        }
    }

    private function clearDebt(Customer $customer, Order $order): void
    {
        if ($order->on_credit && $order->credit_amount > 0) {
            $customer->update(['balance' => max(0, round($customer->balance - $order->credit_amount, 2))]);
        }
    }

    private function releaseFund(Customer $customer, Order $order, float $amount, string $note): void
    {
        $amount = round($amount, 2);
        $customer->update(['fund' => round($customer->fund + $amount, 2)]);
        $order->forceFill(['fund_used' => max(0, round($order->fund_used - $amount, 2))])->save();
        CustomerFundMovement::create([
            'customer_id' => $customer->id, 'type' => 'release', 'amount' => $amount, 'order_id' => $order->id, 'notes' => $note,
        ]);
    }

    private function useFund(Customer $customer, Order $order, float $amount): void
    {
        if ($amount <= 0) {
            return;
        }
        $customer->update(['fund' => round($customer->fund - $amount, 2)]);
        $order->forceFill(['fund_used' => round($order->fund_used + $amount, 2)])->save();
        CustomerFundMovement::create([
            'customer_id' => $customer->id, 'type' => 'use', 'amount' => $amount, 'order_id' => $order->id,
            'notes' => "Orden #{$order->code}",
        ]);
    }
}
