<?php

namespace App\Http\Controllers\Tenant;

use App\Models\Tenant\Reservation;
use App\Services\TableAvailability;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ReservationController extends TenantController
{
    public function __construct(private TableAvailability $availability) {}

    public function index(Request $request)
    {
        $q = Reservation::orderBy('reserved_at');
        if ($request->filled('date')) {
            $q->whereDate('reserved_at', $request->string('date'));
        } else {
            $q->where('reserved_at', '>=', now()->startOfDay());
        }

        return $q->get();
    }

    public function store(Request $request)
    {
        $data = $this->validated($request);
        $this->assertTableFree($data['table_id'] ?? null, $data['reserved_at'], $data['status'] ?? 'pending', null);

        return response()->json(Reservation::create($data), 201);
    }

    public function update(Request $request, $business, int $id)
    {
        $r = Reservation::findOrFail($id);
        $data = $this->validated($request, true);
        $this->assertTableFree($data['table_id'] ?? $r->table_id, $data['reserved_at'] ?? $r->reserved_at, $data['status'] ?? $r->status, $r->id);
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
        $other = $this->availability->conflict((int) $tableId, \Illuminate\Support\Carbon::parse($at), $exceptId);
        if ($other) {
            throw \Illuminate\Validation\ValidationException::withMessages(['table_id' => 'La mesa ya está reservada para '.$this->availability->describe($other)
                .' (cada reservación ocupa la mesa '.TableAvailability::DURATION.' minutos).']);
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
