<?php

namespace App\Http\Controllers\Tenant;

use App\Models\Tenant\CashMovement;
use App\Models\Tenant\CashSession;
use App\Models\Tenant\Order;
use App\Services\StaffDebts;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Cash register shifts: open, movements, close with expected vs counted. */
class CashController extends TenantController
{
    public function __construct(private StaffDebts $debts) {}

    public function current()
    {
        $session = $this->openCashSession();

        return ['session' => $session ? $this->summary($session) : null];
    }

    public function history()
    {
        return CashSession::whereNotNull('closed_at')->latest('opened_at')->limit(60)->get()
            ->map(fn ($s) => $this->summary($s));
    }

    public function open(Request $request)
    {
        $data = $request->validate(['opening_amount' => 'required|numeric|min:0']);
        if ($this->openCashSession()) {
            throw ValidationException::withMessages(['cash' => 'Ya hay una caja abierta.']);
        }
        $session = CashSession::create([
            'opened_by' => $request->user()->id,
            'opening_amount' => $data['opening_amount'],
            'opened_at' => now(),
        ]);

        return response()->json(['session' => $this->summary($session)], 201);
    }

    public function movement(Request $request)
    {
        $data = $request->validate([
            'type' => ['required', Rule::in(['in', 'out'])],
            'amount' => 'required|numeric|gt:0',
            'reason' => 'required|string|max:190',
        ]);
        $session = $this->openCashSession();
        abort_unless($session, 422, 'No hay caja abierta.');
        CashMovement::create(['cash_session_id' => $session->id] + $data);

        return ['session' => $this->summary($session->fresh())];
    }

    public function close(Request $request)
    {
        $business = $this->business($request);
        $data = $request->validate([
            'closing_amount' => 'required|numeric|min:0',
            'notes' => 'nullable|string|max:500',
            'responsible_user_id' => 'nullable|integer',
        ]);
        $session = $this->openCashSession();
        abort_unless($session, 422, 'No hay caja abierta.');
        abort_if(Order::where('status', 'open')->whereHas('items')->exists() && ! $request->boolean('force'), 422,
            'Hay órdenes abiertas. Ciérralas o confirma el cierre forzado.');

        // who answers for a shortage: whoever opened the shift (an owner/admin may pick someone else)
        $isAdmin = in_array($request->attributes->get('role'), ['owner', 'admin'], true);
        $responsible = (int) (($isAdmin ? $data['responsible_user_id'] ?? null : null) ?: $session->opened_by);
        if (! $business->users()->where('users.id', $responsible)->exists() && empty($data['responsible_user_id'])) {
            $responsible = (int) $request->user()->id; // the opener left the business: whoever closes answers
        }
        $this->debts->assertMember($business, $responsible);

        $debt = $this->tenantDb()->transaction(function () use ($session, $data, $request, $responsible) {
            // two simultaneous closes: only the first one gets through
            $session = CashSession::lockForUpdate()->findOrFail($session->id);
            abort_if($session->closed_at, 422, 'La caja ya fue cerrada.');
            $summary = $this->summary($session);
            $session->update([
                'expected_amount' => $summary['expected_cash'],
                'closing_amount' => $data['closing_amount'],
                'notes' => $data['notes'] ?? null,
                'closed_by' => $request->user()->id,
                'closed_at' => now(),
                'responsible_user_id' => $responsible,
            ]);

            // counted less than expected: the shortage is charged to the responsible worker
            $diff = round($data['closing_amount'] - $summary['expected_cash'], 2);

            return $diff < 0 ? $this->debts->open($responsible, 'cash_shortage',
                'Faltante de efectivo en el cierre de caja #'.$session->id, -$diff, [
                    'cash_session_id' => $session->id, 'created_by' => $request->user()->id,
                    'details' => ['expected' => $summary['expected_cash'], 'counted' => (float) $data['closing_amount']],
                ]) : null;
        });

        return ['session' => $this->summary($session->fresh()), 'debt' => $debt];
    }

    private function summary(CashSession $session): array
    {
        $byMethod = Order::where('cash_session_id', $session->id)->where('status', 'paid')
            ->selectRaw('payment_method, COUNT(*) as orders, SUM(total) as total')
            ->groupBy('payment_method')->get()
            ->mapWithKeys(fn ($r) => [$r->payment_method => ['orders' => (int) $r->orders, 'total' => round((float) $r->total, 2)]]);

        $movements = $session->movements()->latest()->get();
        $in = (float) $movements->where('type', 'in')->sum('amount');
        $out = (float) $movements->where('type', 'out')->sum('amount');
        $cashSales = $byMethod['cash']['total'] ?? 0;
        $expected = round($session->opening_amount + $cashSales + $in - $out, 2);

        return [
            'id' => $session->id,
            'opened_at' => $session->opened_at,
            'closed_at' => $session->closed_at,
            'opening_amount' => $session->opening_amount,
            'closing_amount' => $session->closing_amount,
            'sales_by_method' => $byMethod,
            'sales_total' => round($byMethod->sum('total'), 2),
            'cash_in' => $in,
            'cash_out' => $out,
            'expected_cash' => $session->closed_at ? $session->expected_amount : $expected,
            'difference' => $session->closed_at ? round($session->closing_amount - $session->expected_amount, 2) : null,
            'movements' => $movements,
            'notes' => $session->notes,
        ];
    }
}
