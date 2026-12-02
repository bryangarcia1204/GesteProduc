<?php

namespace App\Http\Controllers\Tenant;

use App\Models\Tenant\CashMovement;
use App\Models\Tenant\DebtPayment;
use App\Models\Tenant\Product;
use App\Models\Tenant\StaffDebt;
use App\Models\Tenant\StockMovement;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Debts of the workers. A debt only leaves a worker's user when it is paid in money
 * or an owner/admin validates that the product was physically returned. Nobody (but
 * the owner) can clear their own debt, and there is no way to simply forgive one.
 */
class DebtController extends TenantController
{
    /** Owner/admin see everyone's debts; any other worker only their own. */
    public function index(Request $request)
    {
        $q = StaffDebt::with('payments')->latest();
        if (! $this->isAdmin($request)) {
            $q->where('user_id', $request->user()->id);
        } elseif ($request->filled('user_id')) {
            $q->where('user_id', $request->integer('user_id'));
        }
        if ($request->input('status', 'open') === 'open') {
            $q->whereIn('status', StaffDebt::OPEN);
        }

        $debts = $q->limit(300)->get();
        $names = User::whereIn('id', $debts->pluck('user_id')->unique())->pluck('name', 'id');

        return $debts->map(fn (StaffDebt $d) => $d->toArray() + ['user_name' => $names[$d->user_id] ?? '—'])->values();
    }

    /** Open balance per worker (owner/admin). */
    public function summary()
    {
        $open = StaffDebt::whereIn('status', StaffDebt::OPEN)->get();
        $names = User::whereIn('id', $open->pluck('user_id')->unique())->pluck('name', 'id');

        return [
            'total' => round($open->sum('balance'), 2),
            'by_user' => $open->groupBy('user_id')->map(fn ($g, $uid) => [
                'user_id' => (int) $uid, 'name' => $names[$uid] ?? '—', 'count' => $g->count(), 'balance' => round($g->sum('balance'), 2),
            ])->sortByDesc('balance')->values(),
        ];
    }

    /** Money received for a debt. */
    public function pay(Request $request, $business, int $id)
    {
        $data = $request->validate([
            'amount' => 'required|numeric|min:0.01',
            'method' => ['required', Rule::in(['cash', 'card', 'transfer'])],
            // card / transfer leave no trace in the register: a reference is mandatory
            'notes' => [Rule::requiredIf($request->input('method') !== 'cash'), 'nullable', 'string', 'max:190'],
        ], ['notes.required' => 'Indica la referencia del pago (número de operación o comprobante).']);

        return $this->tenantDb()->transaction(function () use ($request, $id, $data) {
            $debt = $this->openDebt($request, $id);
            $amount = round((float) $data['amount'], 2);
            if ($amount > $debt->balance + 0.004) {
                throw ValidationException::withMessages(['amount' => 'El monto es mayor que lo que se debe ('.number_format($debt->balance, 2).').']);
            }

            $movementId = null;
            if ($data['method'] === 'cash') {
                $session = $this->openCashSession();
                if (! $session) {
                    throw ValidationException::withMessages(['cash' => 'Abre la caja para recibir el pago en efectivo.']);
                }
                $movementId = CashMovement::create([
                    'cash_session_id' => $session->id, 'type' => 'in', 'amount' => $amount,
                    'reason' => 'Pago de deuda: '.$debt->concept,
                ])->id;
            }

            DebtPayment::create([
                'debt_id' => $debt->id, 'amount' => $amount, 'method' => $data['method'],
                'cash_movement_id' => $movementId, 'user_id' => $request->user()->id, 'notes' => $data['notes'] ?? null,
            ]);

            $debt->paid_amount = round($debt->paid_amount + $amount, 2);
            if ($debt->paid_amount + 0.004 >= $debt->amount) {
                $debt->fill(['status' => 'paid', 'resolved_by' => $request->user()->id, 'resolved_at' => now()]);
            }
            $debt->save();

            return $debt->load('payments');
        });
    }

    /** The worker (or an owner/admin) reports that the product was recovered; it still has to be validated. */
    public function reportRecovery(Request $request, $business, int $id)
    {
        $data = $request->validate(['note' => 'required|string|max:500']);

        return $this->tenantDb()->transaction(function () use ($request, $id, $data) {
            $debt = StaffDebt::lockForUpdate()->findOrFail($id);
            abort_unless($this->isAdmin($request) || $debt->user_id === $request->user()->id, 403, 'Esta deuda no es tuya.');
            $this->assertRecoverable($debt); // re-checked under the lock: a settled debt never comes back to life

            $debt->update(['status' => 'recovery_reported', 'recovery_note' => $data['note'], 'recovery_reported_at' => now()]);

            return $debt->load('payments');
        });
    }

    /** Owner/admin confirm the product is physically back: stock returns to the shelf and the debt is cleared. */
    public function validateRecovery(Request $request, $business, int $id)
    {
        $data = $request->validate(['note' => 'nullable|string|max:500']);

        return $this->tenantDb()->transaction(function () use ($request, $id, $data) {
            $debt = $this->openDebt($request, $id);
            $this->assertRecoverable($debt);
            // money already received and the product back would pay the business twice
            abort_if($debt->paid_amount > 0, 422, 'Esta deuda ya tiene pagos en dinero: no se puede validar la devolución del producto. Cobra el resto en dinero.');

            foreach ($debt->details['items'] ?? [] as $row) {
                if (empty($row['product_id']) || empty($row['stock_deducted'])) {
                    continue;
                }
                $product = Product::lockForUpdate()->find($row['product_id']);
                if ($product && $product->track_stock) {
                    $product->stock = $product->stock + $row['quantity'];
                    $product->save();
                    StockMovement::create([
                        'product_id' => $product->id, 'type' => 'return', 'quantity' => $row['quantity'],
                        'stock_after' => $product->stock, 'reason' => 'Producto recuperado: '.$debt->concept,
                        'user_id' => $request->user()->id,
                    ]);
                }
            }

            $debt->fill([
                'status' => 'returned', 'resolved_by' => $request->user()->id, 'resolved_at' => now(),
                'resolution_note' => $data['note'] ?? null,
            ])->save();

            return $debt->load('payments');
        });
    }

    /** Owner/admin reject a reported recovery: the debt stays open. */
    public function rejectRecovery(Request $request, $business, int $id)
    {
        $data = $request->validate(['note' => 'required|string|max:500']);
        $debt = $this->openDebt($request, $id);
        abort_unless($debt->status === 'recovery_reported', 422, 'No hay una recuperación reportada.');
        $debt->update(['status' => 'open', 'resolution_note' => $data['note']]);

        return $debt->load('payments');
    }

    // ---------------------------------------------------------------------

    private function isAdmin(Request $request): bool
    {
        return in_array($request->attributes->get('role'), ['owner', 'admin'], true);
    }

    /** An open debt the actor may settle: nobody but the owner clears their own. */
    private function openDebt(Request $request, int $id): StaffDebt
    {
        $debt = StaffDebt::lockForUpdate()->findOrFail($id);
        abort_unless(in_array($debt->status, StaffDebt::OPEN, true), 422, 'Esta deuda ya está saldada.');
        abort_if($debt->user_id === $request->user()->id && $request->attributes->get('role') !== 'owner', 403,
            'No puedes saldar tu propia deuda: debe hacerlo otro administrador o el dueño.');

        return $debt;
    }

    private function assertRecoverable(StaffDebt $debt): void
    {
        abort_unless(in_array($debt->status, StaffDebt::OPEN, true), 422, 'Esta deuda ya está saldada.');
        abort_if(in_array($debt->kind, ['cash_shortage', 'unfired_order'], true), 422, 'Esta deuda solo se salda pagando.');
    }
}
