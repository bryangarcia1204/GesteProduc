<?php

namespace App\Http\Controllers\Tenant;

use App\Models\Tenant\CashMovement;
use App\Models\Tenant\DebtPayment;
use App\Models\Tenant\Product;
use App\Models\Tenant\StaffDebt;
use App\Models\Tenant\StockMovement;
use App\Models\User;
use App\Services\TenantManager;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Debts of the workers. A debt only leaves a worker's user when it is paid in money
 * or an owner/admin validates that the product was physically returned. Nobody (but
 * the owner) can clear their own debt, and there is no way to simply forgive one.
 * A card / transfer payment reported by the debtor stays pending until an owner/admin confirms it.
 */
class DebtController extends TenantController
{
    /** Private disk (storage/app/private): the proofs are never served publicly. */
    private const PROOF_DISK = 'local';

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

    /**
     * Money received for a debt.
     *  - Owner/admin register cash, card or transfer payments of someone else's debt: they count right away
     *    (cash goes through the open register).
     *  - Anybody else (the debtor reporting their own card / transfer payment, or an admin paying their own
     *    debt) leaves the payment "pending": it does not reduce the debt until an owner/admin confirms it.
     * Card / transfer need a reference and may carry a proof (image or PDF, at most 5 MB).
     */
    public function pay(Request $request, $business, int $id)
    {
        $data = $request->validate([
            'amount' => 'required|numeric|min:0.01',
            'method' => ['required', Rule::in(['cash', 'card', 'transfer'])],
            // card / transfer leave no trace in the register: a reference is mandatory
            'notes' => [Rule::requiredIf($request->input('method') !== 'cash'), 'nullable', 'string', 'max:190'],
            'proof' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,gif,pdf', 'max:5120'],
        ], [
            'notes.required' => 'Indica la referencia del pago (número de operación o comprobante).',
            'proof.mimes' => 'El comprobante debe ser una imagen (JPG, PNG, WEBP, GIF) o un PDF.',
            'proof.max' => 'El comprobante no puede pesar más de 5 MB.',
        ]);
        if ($data['method'] === 'cash' && $request->hasFile('proof')) {
            throw ValidationException::withMessages(['proof' => 'El pago en efectivo no lleva comprobante: entra a la caja.']);
        }

        $proofPath = null;
        try {
            return $this->tenantDb()->transaction(function () use ($request, $id, $data, &$proofPath) {
                $debt = StaffDebt::lockForUpdate()->findOrFail($id);
                abort_unless(in_array($debt->status, StaffDebt::OPEN, true), 422, 'Esta deuda ya está saldada.');
                $settlesNow = $this->canSettle($request, $debt);
                if (! $settlesNow) {
                    abort_unless($debt->user_id === $request->user()->id, 403, 'Esta deuda no es tuya.');
                    abort_if($data['method'] === 'cash', 403, $this->isAdmin($request)
                        ? 'No puedes saldar tu propia deuda: debe hacerlo otro administrador o el dueño.'
                        : 'El pago en efectivo lo recibe el dueño o un administrador en caja. Si pagaste con tarjeta o transferencia, regístralo con la referencia.');
                }

                $amount = round((float) $data['amount'], 2);
                $available = round($debt->balance - $this->pendingAmount($debt), 2);
                if ($amount > $available + 0.004) {
                    throw ValidationException::withMessages(['amount' => $available < $debt->balance
                        ? 'El monto es mayor que lo que falta por pagar ('.number_format($available, 2).'): hay pagos pendientes de confirmación.'
                        : 'El monto es mayor que lo que se debe ('.number_format($debt->balance, 2).').']);
                }

                $movementId = null;
                if ($data['method'] === 'cash') {
                    $session = $this->openCashSession();
                    if (! $session) {
                        throw ValidationException::withMessages(['cash' => 'Abre la caja para recibir el pago en efectivo.']);
                    }
                    $movementId = CashMovement::create([
                        'cash_session_id' => $session->id, 'type' => 'in', 'amount' => $amount,
                        'reason' => 'Pago de deuda: '.$debt->concept, 'user_id' => $request->user()->id,
                    ])->id;
                }

                $proof = $request->file('proof');
                if ($proof) {
                    $proofPath = $proof->store($this->proofDirectory(), self::PROOF_DISK);
                }

                DebtPayment::create([
                    'debt_id' => $debt->id, 'amount' => $amount, 'method' => $data['method'],
                    'cash_movement_id' => $movementId, 'user_id' => $request->user()->id, 'notes' => $data['notes'] ?? null,
                    'status' => $settlesNow ? DebtPayment::CONFIRMED : DebtPayment::PENDING,
                    'proof_path' => $proofPath ?: null,
                    'proof_name' => $proof ? mb_substr($proof->getClientOriginalName(), 0, 190) : null,
                    'proof_mime' => $proof?->getMimeType(),
                    'reviewed_by' => $settlesNow ? $request->user()->id : null,
                    'reviewed_at' => $settlesNow ? now() : null,
                ]);

                if ($settlesNow) {
                    $this->applyPayment($request, $debt, $amount);
                }

                return $debt->load('payments');
            });
        } catch (\Throwable $e) {
            // the payment was not saved: do not keep an orphan proof
            if ($proofPath) {
                Storage::disk(self::PROOF_DISK)->delete($proofPath);
            }
            throw $e;
        }
    }

    /** Card / transfer payments waiting for a confirmation (owner/admin). */
    public function pendingPayments()
    {
        $payments = DebtPayment::with('debt.payments')->where('status', DebtPayment::PENDING)->oldest()->limit(200)->get();
        $names = User::whereIn('id', $payments->pluck('user_id')->merge($payments->pluck('debt.user_id'))->filter()->unique())->pluck('name', 'id');

        return $payments->map(fn (DebtPayment $p) => $p->toArray() + [
            'registered_by_name' => $names[$p->user_id] ?? '—',
            'debtor_id' => $p->debt?->user_id,
            'debtor_name' => $names[$p->debt?->user_id] ?? '—',
            'debt_concept' => $p->debt?->concept,
            'debt_balance' => $p->debt?->balance,
        ])->values();
    }

    /** Owner/admin confirm a pending card / transfer payment: only now it reduces the debt. */
    public function confirmPayment(Request $request, $business, int $id, int $paymentId)
    {
        $data = $request->validate(['note' => 'nullable|string|max:500']);

        return $this->tenantDb()->transaction(function () use ($request, $id, $paymentId, $data) {
            $debt = StaffDebt::lockForUpdate()->findOrFail($id);
            $payment = $this->pendingPayment($debt, $paymentId);
            abort_unless(in_array($debt->status, StaffDebt::OPEN, true), 422, 'La deuda ya está saldada: rechaza este pago.');
            abort_unless($this->canSettle($request, $debt), 403, 'No puedes confirmar pagos de tu propia deuda: debe hacerlo otro administrador o el dueño.');
            if ($payment->amount > $debt->balance + 0.004) {
                throw ValidationException::withMessages(['amount' => 'El pago es mayor que lo que se debe hoy ('.number_format($debt->balance, 2).'): recházalo.']);
            }

            $payment->update([
                'status' => DebtPayment::CONFIRMED, 'reviewed_by' => $request->user()->id, 'reviewed_at' => now(),
                'review_note' => $data['note'] ?? null,
            ]);
            $this->applyPayment($request, $debt, $payment->amount);

            return $debt->load('payments');
        });
    }

    /** Owner/admin reject a pending payment (with the reason): the debt stays as it was. */
    public function rejectPayment(Request $request, $business, int $id, int $paymentId)
    {
        $data = $request->validate(['note' => 'required|string|max:500'], ['note.required' => 'Indica el motivo del rechazo.']);

        return $this->tenantDb()->transaction(function () use ($request, $id, $paymentId, $data) {
            $debt = StaffDebt::lockForUpdate()->findOrFail($id);
            $payment = $this->pendingPayment($debt, $paymentId);
            abort_unless($this->canSettle($request, $debt), 403, 'No puedes revisar pagos de tu propia deuda: debe hacerlo otro administrador o el dueño.');

            $payment->update([
                'status' => DebtPayment::REJECTED, 'reviewed_by' => $request->user()->id, 'reviewed_at' => now(),
                'review_note' => $data['note'],
            ]);

            return $debt->load('payments');
        });
    }

    /** The proof of a payment: only owner/admin and the debtor may download it. */
    public function proof(Request $request, $business, int $id, int $paymentId)
    {
        $debt = StaffDebt::findOrFail($id);
        abort_unless($this->isAdmin($request) || $debt->user_id === $request->user()->id, 403, 'Esta deuda no es tuya.');
        $payment = DebtPayment::where('debt_id', $debt->id)->findOrFail($paymentId);
        // the file must belong to this business' folder (defence in depth against a forged path)
        abort_unless($payment->proof_path && str_starts_with($payment->proof_path, $this->proofDirectory().'/'), 404, 'Este pago no tiene comprobante.');
        abort_unless(Storage::disk(self::PROOF_DISK)->exists($payment->proof_path), 404, 'El comprobante ya no está disponible.');

        return Storage::disk(self::PROOF_DISK)->download($payment->proof_path, $payment->proof_name ?: basename($payment->proof_path));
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
            abort_if($this->pendingAmount($debt) > 0, 422, 'Esta deuda tiene pagos pendientes de confirmación: confírmalos o recházalos primero.');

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

    /** Adds a confirmed payment to the debt and closes it once it is fully paid. */
    private function applyPayment(Request $request, StaffDebt $debt, float $amount): void
    {
        $debt->paid_amount = round($debt->paid_amount + $amount, 2);
        if ($debt->paid_amount + 0.004 >= $debt->amount) {
            $debt->fill(['status' => 'paid', 'resolved_by' => $request->user()->id, 'resolved_at' => now()]);
        }
        $debt->save();
    }

    /** Owner/admin settle debts, but nobody but the owner settles their own. */
    private function canSettle(Request $request, StaffDebt $debt): bool
    {
        return $this->isAdmin($request)
            && ($debt->user_id !== $request->user()->id || $request->attributes->get('role') === 'owner');
    }

    private function pendingAmount(StaffDebt $debt): float
    {
        return round((float) DebtPayment::where('debt_id', $debt->id)->where('status', DebtPayment::PENDING)->sum('amount'), 2);
    }

    private function pendingPayment(StaffDebt $debt, int $paymentId): DebtPayment
    {
        $payment = DebtPayment::where('debt_id', $debt->id)->lockForUpdate()->findOrFail($paymentId);
        abort_unless($payment->status === DebtPayment::PENDING, 422, 'Este pago ya fue revisado.');

        return $payment;
    }

    /** Private folder of the proofs of the business in use (one per business, never shared). */
    private function proofDirectory(): string
    {
        return 'debt-proofs/business-'.app(TenantManager::class)->currentId();
    }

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
