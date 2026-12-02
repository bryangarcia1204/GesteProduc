<?php

namespace App\Http\Controllers\Tenant;

use App\Models\Tenant\DiningTable;
use App\Models\Tenant\Reservation;
use App\Services\TableAvailability;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ReservationController extends TenantController
{
    public function __construct(private TableAvailability $availability) {}

    public function index(Request $request)
    {
        $this->availability->expireNoShows();
        $q = Reservation::orderBy('reserved_at');
        if ($request->filled('date')) {
            $q->whereDate('reserved_at', $request->string('date'));
        } else {
            $q->where('reserved_at', '>=', now()->startOfDay());
        }

        return $q->get();
    }

    /**
     * Notices for the staff: reservations of the next ALERT_AHEAD minutes, the late ones (time passed,
     * still inside the tolerance, nobody seated) and live reservations whose table is out of service.
     */
    public function alerts(Request $request)
    {
        $this->availability->expireNoShows();
        $live = Reservation::whereIn('status', ['pending', 'confirmed'])->orderBy('reserved_at');
        $fields = ['id', 'customer_name', 'phone', 'people', 'reserved_at', 'table_id', 'status'];

        $outOfService = $this->business($request)->hasModule('tables')
            ? DiningTable::where('status', DiningTable::OUT_OF_SERVICE)->pluck('id') : collect();

        return [
            'upcoming' => (clone $live)->whereBetween('reserved_at', [now(), now()->addMinutes(TableAvailability::ALERT_AHEAD)])->get($fields),
            'late' => (clone $live)->where('reserved_at', '<', now())->get($fields)->map(fn ($r) => [
                ...$r->toArray(), 'minutes_late' => (int) $r->reserved_at->diffInMinutes(now()),
                'no_show_at' => $r->reserved_at->copy()->addMinutes(TableAvailability::GRACE_AFTER)->toIso8601String(),
            ]),
            'out_of_service' => $outOfService->isEmpty() ? [] : (clone $live)->whereIn('table_id', $outOfService)->get($fields),
            'tolerance' => TableAvailability::GRACE_AFTER,
            'ahead' => TableAvailability::ALERT_AHEAD,
        ];
    }

    public function store(Request $request)
    {
        $data = $this->validated($request);
        $this->assertTableFree($data['table_id'] ?? null, $data['reserved_at'], $data['status'] ?? 'pending', null);
        $this->assertTableInService($data['table_id'] ?? null, $data['status'] ?? 'pending');

        return response()->json(Reservation::create($data), 201);
    }

    public function update(Request $request, $business, int $id)
    {
        $r = Reservation::findOrFail($id);
        $data = $this->validated($request, true);
        // "table_id": null unassigns the table (it must not fall back to the current one)
        $tableId = array_key_exists('table_id', $data) ? $data['table_id'] : $r->table_id;
        $status = $data['status'] ?? $r->status;
        $this->assertTableFree($tableId, $data['reserved_at'] ?? $r->reserved_at, $status, $r->id);
        // a reservation already on a table that went out of service can still be edited, cancelled or
        // moved away, but not moved onto such a table, seated there nor reactivated (cancelled / no-show
        // back to pending) on it
        $tableChanged = (int) $tableId !== (int) $r->table_id;
        $becomesLive = ! in_array($r->status, ['pending', 'confirmed'], true) || $status === 'seated';
        if ($tableChanged || ($status !== $r->status && $becomesLive)) {
            $this->assertTableInService($tableId, $status);
        }
        $r->update($data);

        return $r;
    }

    public function destroy($business, int $id)
    {
        Reservation::findOrFail($id)->delete();

        return response()->noContent();
    }

    /** A table cannot hold two live reservations too close in time. */
    private function assertTableFree($tableId, $at, string $status, ?int $exceptId): void
    {
        if (! $tableId || ! in_array($status, ['pending', 'confirmed', 'seated'], true)) {
            return;
        }
        $other = $this->availability->conflict((int) $tableId, Carbon::parse($at), $exceptId);
        if ($other) {
            throw ValidationException::withMessages(['table_id' => 'La mesa ya está reservada para '.$this->availability->describe($other)
                .' (cada reservación ocupa la mesa '.TableAvailability::DURATION.' minutos).']);
        }
    }

    private function assertTableInService($tableId, string $status): void
    {
        if ($tableId && in_array($status, ['pending', 'confirmed', 'seated'], true)) {
            $this->availability->assertInService((int) $tableId);
        }
    }

    private function validated(Request $request, bool $partial = false): array
    {
        $req = $partial ? 'sometimes' : 'required';

        return $request->validate([
            'customer_name' => "$req|string|max:120",
            'phone' => 'nullable|string|max:40',
            'people' => 'nullable|integer|min:1|max:500',
            'reserved_at' => "$req|date",
            'table_id' => ['nullable', 'integer', $this->exists('dining_tables')],
            'status' => ['nullable', Rule::in(['pending', 'confirmed', 'seated', 'completed', 'cancelled', 'no_show'])],
            'notes' => 'nullable|string|max:500',
        ]);
    }
}
