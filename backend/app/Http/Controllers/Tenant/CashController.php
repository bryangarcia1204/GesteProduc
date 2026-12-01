<?php

namespace App\Http\Controllers\Tenant;

use App\Models\Tenant\CashMovement;
use App\Models\Tenant\CashSession;
use App\Models\Tenant\Order;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Cash register shifts: open, movements, close with expected vs counted. */
class CashController extends TenantController
{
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
        $data = $request->validate([
            'closing_amount' => 'required|numeric|min:0',
            'notes' => 'nullable|string|max:500',
        ]);
        $session = $this->openCashSession();
        abort_unless($session, 422, 'No hay caja abierta.');
        abort_if(Order::where('status', 'open')->whereHas('items')->exists() && ! $request->boolean('force'), 422,
            'Hay órdenes abiertas. Ciérralas o confirma el cierre forzado.');

        $summary = $this->summary($session);
        $session->update([
            'expected_amount' => $summary['expected_cash'],
            'closing_amount' => $data['closing_amount'],
            'notes' => $data['notes'] ?? null,
            'closed_by' => $request->user()->id,
            'closed_at' => now(),
        ]);

        return ['session' => $this->summary($session->fresh())];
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
