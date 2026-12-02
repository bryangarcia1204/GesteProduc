<?php

namespace App\Services;

use App\Models\Business;
use App\Models\Tenant\Customer;
use App\Models\Tenant\CustomerFundMovement;
use App\Models\Tenant\Order;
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
