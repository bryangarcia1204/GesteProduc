<?php

namespace App\Http\Controllers\Tenant;

use App\Models\Tenant\CashMovement;
use App\Models\Tenant\CashSession;
use App\Models\Tenant\Order;
use App\Models\Tenant\StaffDebt;
use App\Models\User;
use App\Services\ShiftClose;
use App\Services\StaffDebts;
use App\Services\TenantManager;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Cash register shifts: open, movements, close with expected vs counted. */
class CashController extends TenantController
{
    public function __construct(private StaffDebts $debts, private ShiftClose $shift) {}

    /** Per-business setting: only the owner or an admin may take cash out of the register. */
    public const SETTING_OUT_ADMIN_ONLY = 'cash_out_admin_only';

    public function current()
    {
        $session = $this->openCashSession();

        return ['session' => $session ? $this->summary($session) : null, 'settings' => $this->cashSettings()];
    }

    public function settings()
    {
        return $this->cashSettings();
    }

    /** Owner/admin: register settings of the business. */
    public function updateSettings(Request $request)
    {
        $data = $request->validate(['out_admin_only' => 'required|boolean']);
        app(TenantManager::class)->settings()->updateOrInsert(
            ['business_id' => app(TenantManager::class)->currentId(), 'key' => self::SETTING_OUT_ADMIN_ONLY],
            ['value' => $data['out_admin_only'] ? '1' : '0'],
        );

        return $this->cashSettings();
    }

    /** @return array{out_admin_only: bool} */
    private function cashSettings(): array
    {
        return ['out_admin_only' => app(TenantManager::class)->settings()->where('key', self::SETTING_OUT_ADMIN_ONLY)->value('value') === '1'];
    }

    public function history(Request $request)
    {
        abort_unless($this->isAdmin($request), 403, 'Solo el dueño o un administrador puede ver el historial de cierres.');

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
            'reason' => 'nullable|string|max:190',
        ]);
        $data['reason'] = trim((string) ($data['reason'] ?? '')) ?: null;
        $isAdmin = $this->isAdmin($request);
        if ($data['type'] === 'out' && ! $isAdmin) {
            abort_if($this->cashSettings()['out_admin_only'], 403, 'Solo el dueño o un administrador puede registrar salidas de efectivo.');
            if (mb_strlen((string) $data['reason']) < 3) {
                throw ValidationException::withMessages(['reason' => 'Describe el motivo de la salida de efectivo.']);
            }
        }
        if ($data['type'] === 'in' && ! $data['reason']) {
            throw ValidationException::withMessages(['reason' => 'Indica el motivo de la entrada de efectivo.']);
        }
        $session = $this->openCashSession();
        abort_unless($session, 422, 'No hay caja abierta.');
        CashMovement::create(['cash_session_id' => $session->id, 'user_id' => $request->user()->id] + $data);

        return ['session' => $this->summary($session->fresh())];
    }

    /** What the person closing the shift has to look at (blind inventory count + orders left open). */
    public function closeSheet()
    {
        $session = $this->openCashSession();
        abort_unless($session, 422, 'No hay caja abierta.');

        return ['session' => $this->summary($session)] + $this->shift->sheet($session);
    }

    /**
     * Closes the shift: orders left open, blind inventory count and cash count (see ShiftClose).
     * Everything is applied in one transaction; the response says what the close found.
     */
    public function close(Request $request)
    {
        $business = $this->business($request);
        $isAdmin = $this->isAdmin($request);
        $data = $request->validate([
            'closing_amount' => 'required|numeric|min:0',
            'notes' => 'nullable|string|max:500',
            'responsible_user_id' => 'nullable|integer',
            'force' => 'boolean',
            'counts' => 'nullable|array|max:20000', // big catalogs: every tracked product is counted
            'counts.*.product_id' => 'required|integer',
            'counts.*.counted' => 'required|numeric|min:0|max:100000000',
            'skip_count' => 'boolean',
            'return_days' => 'nullable|integer|min:1|max:60',
            'carry_orders' => 'nullable|array',
            'carry_orders.*' => 'integer',
            'explanations' => 'nullable|array',
            'explanations.*' => 'nullable|string|max:500',
        ]);
        abort_if(($request->boolean('skip_count') || ! empty($data['carry_orders'])) && ! $isAdmin, 403,
            'Solo el dueño o un administrador puede omitir el conteo o dejar órdenes para el siguiente turno.');

        $session = $this->openCashSession();
        abort_unless($session, 422, 'No hay caja abierta.');

        // who answers for the shortages: whoever opened the shift (an owner/admin may pick someone else)
        $responsible = (int) (($isAdmin ? $data['responsible_user_id'] ?? null : null) ?: $session->opened_by);
        if (! $business->users()->where('users.id', $responsible)->exists() && empty($data['responsible_user_id'])) {
            $responsible = (int) $request->user()->id; // the opener left the business: whoever closes answers
        }
        $this->debts->assertMember($business, $responsible);

        // an order left without marchar must be explained before the shift can close
        if ($request->boolean('force')) {
            $missing = $this->shift->missingExplanations($data['explanations'] ?? [], array_map('intval', $isAdmin ? ($data['carry_orders'] ?? []) : []));
            if ($missing) {
                throw ValidationException::withMessages(['explanations' => 'Explica por qué quedaron sin marchar las órdenes: #'.implode(', #', $missing).'.']);
            }
        }

        $result = $this->tenantDb()->transaction(function () use ($session, $data, $request, $responsible, $business, $isAdmin) {
            // two simultaneous closes: only the first one gets through
            $session = CashSession::lockForUpdate()->findOrFail($session->id);
            abort_if($session->closed_at, 422, 'La caja ya fue cerrada.');

            $found = $this->shift->apply($session, $request->user(), $business, $responsible, $isAdmin, $data + ['force' => $request->boolean('force'), 'skip_count' => $request->boolean('skip_count')]);

            $summary = $this->summary($session);
            $session->update([
                'expected_amount' => $summary['expected_cash'],
                'closing_amount' => $data['closing_amount'],
                'notes' => trim(($data['notes'] ?? '').($request->boolean('skip_count') ? ' [Cierre sin conteo de inventario]' : '')) ?: null,
                'closed_by' => $request->user()->id,
                'closed_at' => now(),
                'responsible_user_id' => $responsible,
            ]);

            // counted less than expected: the shortage is charged to the responsible worker
            $diff = round($data['closing_amount'] - $summary['expected_cash'], 2);
            $outflows = $this->outflows($summary['movements']);
            $found['outflows'] = $outflows;
            $found['debt'] = $diff < 0 ? $this->debts->open($responsible, 'cash_shortage',
                'Faltante de efectivo en el cierre de caja #'.$session->id, -$diff, [
                    'cash_session_id' => $session->id, 'created_by' => $request->user()->id,
                    'details' => ['expected' => $summary['expected_cash'], 'counted' => (float) $data['closing_amount'], 'outflows' => $outflows],
                ]) : null;

            // the reconciliation is kept, so the close can be reviewed later (Historial de cierres)
            $report = $this->closeReport($session, $summary, $found, $data, $responsible, $isAdmin, $request->boolean('skip_count'));
            $session->update(['close_report' => $report] + self::reportSummary($report));

            return $found;
        });

        return ['session' => $this->summary($session->fresh())] + $result;
    }

    /**
     * Owner/admin: past shift closes with their totals. The list reads the summary columns stored at
     * close (close_report, a big JSON, is only loaded by the detail).
     */
    public function closes(Request $request)
    {
        $sessions = CashSession::whereNotNull('closed_at')->latest('closed_at')->limit(min(max($request->integer('limit', 60), 1), 300))
            ->get(array_merge(['id', 'opened_at', 'closed_at', 'opened_by', 'closed_by', 'responsible_user_id', 'expected_amount', 'closing_amount', 'notes'], self::SUMMARY_COLUMNS));
        $ids = $sessions->pluck('id');
        $sales = Order::whereIn('cash_session_id', $ids)->where('status', 'paid')
            ->selectRaw('cash_session_id, SUM(total) - SUM(fund_used) as total')->groupBy('cash_session_id')->pluck('total', 'cash_session_id');
        // closes older than the report: their debts are read from the debts table
        $debts = StaffDebt::whereIn('cash_session_id', $sessions->where('has_close_report', false)->pluck('id'))->get()->groupBy('cash_session_id');
        $names = $this->names($sessions->flatMap(fn ($s) => [$s->opened_by, $s->closed_by, $s->responsible_user_id]));

        return $sessions->map(fn (CashSession $s) => $this->closeRow($s, $names, (float) ($sales[$s->id] ?? 0), $debts->get($s->id, collect())))->values();
    }

    /** Owner/admin: one past close with its full reconciliation. */
    public function closeDetail($business, int $id)
    {
        $session = CashSession::whereNotNull('closed_at')->findOrFail($id);
        $names = $this->names([$session->opened_by, $session->closed_by, $session->responsible_user_id]);
        $summary = $this->summary($session);
        $debts = StaffDebt::where('cash_session_id', $session->id)->get();

        $report = $session->close_report ?? [
            // closed before the snapshot existed: rebuild what can still be known
            'legacy' => true,
            'cash' => [
                'opening' => $summary['opening_amount'], 'sales_by_method' => $summary['sales_by_method'], 'sales_total' => $summary['sales_total'],
                'cash_in' => $summary['cash_in'], 'cash_out' => $summary['cash_out'], 'expected' => $summary['expected_cash'],
                'counted' => $summary['closing_amount'], 'difference' => $summary['difference'],
            ],
            'movements' => $this->presentMovements($summary['movements']),
            'outflows' => $this->outflows($summary['movements']),
            'orders' => null, 'reconciliation' => [], 'findings' => [],
            'debts' => $this->presentDebts($debts),
            'skip_count' => null, 'return_days' => null,
        ];

        return ['close' => $this->closeRow($session, $names, (float) $summary['sales_total'], $debts), 'report' => $report, 'orders' => $this->shiftOrders($session)];
    }

    /**
     * Orders closed during the shift: the ones it charged and the ones cancelled while it was open
     * (a cancelled order belongs to no session). Each one opens its history (orders/{id}/events).
     */
    private function shiftOrders(CashSession $session): array
    {
        $columns = ['id', 'code', 'type', 'status', 'total', 'payment_method', 'paid_at', 'cancelled_at', 'cancel_reason', 'tab_name'];
        $paid = Order::where('cash_session_id', $session->id)->where('status', 'paid')->orderBy('paid_at')->limit(500)->get($columns);
        $cancelled = Order::where('status', 'cancelled')->whereBetween('cancelled_at', [$session->opened_at, $session->closed_at])
            ->orderBy('cancelled_at')->limit(500)->get($columns);

        return $paid->concat($cancelled)->sortBy(fn (Order $o) => $o->paid_at ?? $o->cancelled_at)->values()->all();
    }

    /** Summary columns of cash_sessions (filled at close, see reportSummary()). */
    private const SUMMARY_COLUMNS = ['has_close_report', 'close_stock_shortages', 'close_debts_count', 'close_debts_total', 'close_skip_count'];

    /**
     * What the close history shows of a close report, stored next to it so the list does not decode
     * every report. The migration core/0018 backfills the old closes with the same numbers.
     *
     * @return array{has_close_report: bool, close_stock_shortages: int, close_debts_count: int, close_debts_total: float, close_skip_count: ?bool}
     */
    public static function reportSummary(array $report): array
    {
        $debts = collect($report['debts'] ?? []);

        return [
            'has_close_report' => true,
            'close_stock_shortages' => collect($report['reconciliation'] ?? [])->filter(fn ($r) => ($r['difference'] ?? 0) < 0)->count(),
            'close_debts_count' => $debts->count(),
            'close_debts_total' => round((float) $debts->sum('amount'), 2),
            'close_skip_count' => isset($report['skip_count']) ? (bool) $report['skip_count'] : null,
        ];
    }

    /** One line of the close history. */
    private function closeRow(CashSession $s, $names, float $sales, $debts): array
    {
        $hasReport = (bool) $s->has_close_report;
        $legacyDebts = $hasReport ? null : collect($this->presentDebts($debts));

        return [
            'id' => $s->id,
            'opened_at' => $s->opened_at, 'closed_at' => $s->closed_at,
            'opened_by' => $s->opened_by, 'opened_by_name' => $names[$s->opened_by] ?? '—',
            'closed_by' => $s->closed_by, 'closed_by_name' => $names[$s->closed_by] ?? '—',
            'responsible_user_id' => $s->responsible_user_id, 'responsible_name' => $names[$s->responsible_user_id] ?? '—',
            'sales_total' => round($sales, 2),
            'expected_cash' => $s->expected_amount,
            'closing_amount' => $s->closing_amount,
            'difference' => round((float) $s->closing_amount - (float) $s->expected_amount, 2),
            'stock_shortages' => $hasReport ? (int) $s->close_stock_shortages : 0,
            'debts_count' => $hasReport ? (int) $s->close_debts_count : $legacyDebts->count(),
            'debts_total' => $hasReport ? round((float) $s->close_debts_total, 2) : round($legacyDebts->sum('amount'), 2),
            'skip_count' => $hasReport ? $s->close_skip_count : null,
            'has_report' => $hasReport,
            'notes' => $s->notes,
        ];
    }

    /** Snapshot of the close: cash, movements (with who made them), orders, inventory reconciliation and debts. */
    private function closeReport(CashSession $session, array $summary, array $found, array $data, int $responsible, bool $isAdmin, bool $skipCount): array
    {
        $debts = collect($found['debts'] ?? []);
        if (! empty($found['debt']) && ! $debts->contains('id', $found['debt']->id)) {
            $debts->prepend($found['debt']);
        }
        $names = $this->names(collect($found['findings'] ?? [])->pluck('user_id')->push($responsible));

        return [
            'version' => 1,
            'responsible_user_id' => $responsible,
            'responsible_name' => $names[$responsible] ?? '—',
            'cash' => [
                'opening' => (float) $session->opening_amount, 'sales_by_method' => $summary['sales_by_method'], 'sales_total' => $summary['sales_total'],
                'cash_in' => $summary['cash_in'], 'cash_out' => $summary['cash_out'], 'expected' => (float) $summary['expected_cash'],
                'counted' => (float) $data['closing_amount'], 'difference' => round($data['closing_amount'] - $summary['expected_cash'], 2),
            ],
            'movements' => $this->presentMovements($summary['movements']),
            'outflows' => $found['outflows'] ?? [],
            'orders' => $found['orders'] ?? null,
            'reconciliation' => $found['reconciliation'] ?? [],
            'findings' => collect($found['findings'] ?? [])->map(fn ($f) => [
                'id' => $f->id, 'order_id' => $f->order_id, 'code' => $f->details['code'] ?? null, 'amount' => (float) $f->amount,
                'explanation' => $f->explanation, 'user_id' => $f->user_id, 'user_name' => $names[$f->user_id] ?? '—',
            ])->values()->all(),
            'debts' => $this->presentDebts($debts),
            'skip_count' => $skipCount,
            'return_days' => $skipCount ? null : ($isAdmin ? (int) ($data['return_days'] ?? ShiftClose::DEFAULT_RETURN_DAYS) : ShiftClose::DEFAULT_RETURN_DAYS),
        ];
    }

    /** Cash taken out of the register during the shift, with who took it. */
    private function outflows($movements): array
    {
        return collect($this->presentMovements($movements))->where('type', 'out')->values()->all();
    }

    private function presentMovements($movements): array
    {
        $movements = collect($movements);
        $names = $this->names($movements->pluck('user_id'));

        return $movements->map(fn ($m) => [
            'id' => $m->id, 'type' => $m->type, 'amount' => (float) $m->amount, 'reason' => $m->reason,
            'user_id' => $m->user_id, 'user_name' => $m->user_id ? ($names[$m->user_id] ?? '—') : null, 'created_at' => $m->created_at,
        ])->values()->all();
    }

    private function presentDebts($debts): array
    {
        $debts = collect($debts);
        $names = $this->names($debts->pluck('user_id'));

        return $debts->map(fn (StaffDebt $d) => [
            'id' => $d->id, 'kind' => $d->kind, 'concept' => $d->concept, 'amount' => (float) $d->amount,
            'user_id' => $d->user_id, 'user_name' => $names[$d->user_id] ?? '—', 'due_at' => $d->due_at ?? null,
        ])->values()->all();
    }

    /** Names of central users by id. */
    private function names($ids)
    {
        $ids = collect($ids)->filter()->unique()->values();

        return $ids->isEmpty() ? collect() : User::whereIn('id', $ids)->pluck('name', 'id');
    }

    private function isAdmin(Request $request): bool
    {
        return in_array($request->attributes->get('role'), ['owner', 'admin'], true);
    }

    private function summary(CashSession $session): array
    {
        $byMethod = Order::where('cash_session_id', $session->id)->where('status', 'paid')
            ->selectRaw('payment_method, COUNT(*) as orders, SUM(total) - SUM(fund_used) as total') // the fund never goes through the register
            ->groupBy('payment_method')->get()
            ->mapWithKeys(fn ($r) => [$r->payment_method => ['orders' => (int) $r->orders, 'total' => round((float) $r->total, 2)]]);

        $movements = $session->movements()->latest()->get();
        $names = $this->names($movements->pluck('user_id'));
        $movements->each(fn ($m) => $m->setAttribute('user_name', $m->user_id ? ($names[$m->user_id] ?? '—') : null));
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
