<?php

namespace App\Http\Controllers\Tenant;

use App\Models\Tenant\ShiftFinding;
use App\Models\User;
use App\Services\StaffDebts;
use Illuminate\Http\Request;

/**
 * Orders left WITHOUT marchar when a shift was closed. The worker explained why; an owner/admin
 * decides whether the value is charged to them (a debt) or the case is dismissed.
 */
class ShiftFindingController extends TenantController
{
    public function __construct(private StaffDebts $debts) {}

    /** Owner/admin see everyone's; any other worker only their own. */
    public function index(Request $request)
    {
        $q = ShiftFinding::latest();
        if (! $this->isAdmin($request)) {
            $q->where('user_id', $request->user()->id);
        }
        if ($request->input('status', 'pending') === 'pending') {
            $q->where('status', 'pending');
        }

        $rows = $q->limit(200)->get();
        $names = User::whereIn('id', $rows->pluck('user_id')->unique())->pluck('name', 'id');

        return $rows->map(fn (ShiftFinding $f) => $f->toArray() + ['user_name' => $names[$f->user_id] ?? '—'])->values();
    }

    public function decide(Request $request, $business, int $id)
    {
        $data = $request->validate([
            'apply' => 'required|boolean',
            'note' => 'nullable|string|max:500',
        ]);

        return $this->tenantDb()->transaction(function () use ($request, $id, $data) {
            $f = ShiftFinding::lockForUpdate()->findOrFail($id);
            abort_unless($f->status === 'pending', 422, 'Este caso ya fue resuelto.');
            // the worker involved cannot be the one who forgives it (only the owner can decide on themselves)
            abort_if($f->user_id === $request->user()->id && $request->attributes->get('role') !== 'owner', 403,
                'No puedes resolver un caso tuyo: debe hacerlo otro administrador o el dueño.');

            $debt = null;
            if ($data['apply']) {
                $debt = $this->debts->open($f->user_id, 'unfired_order',
                    "Orden #{$f->details['code']} dejada sin marchar al cerrar el turno: {$f->explanation}", $f->amount, [
                        'order_id' => $f->order_id, 'cash_session_id' => $f->cash_session_id, 'created_by' => $request->user()->id,
                        'details' => ['reason' => $f->explanation, 'items' => $f->details['items'] ?? []],
                    ]);
            }

            $f->update([
                'status' => $data['apply'] ? 'debt_applied' : 'dismissed', 'decided_by' => $request->user()->id,
                'decided_at' => now(), 'decision_note' => $data['note'] ?? null, 'debt_id' => $debt?->id,
            ]);

            return $f->toArray() + ['debt' => $debt];
        });
    }

    private function isAdmin(Request $request): bool
    {
        return in_array($request->attributes->get('role'), ['owner', 'admin'], true);
    }
}
