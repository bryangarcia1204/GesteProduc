<?php

namespace App\Http\Controllers\Tenant;

use App\Models\Tenant\DiningTable;
use App\Models\Tenant\Order;
use App\Models\Tenant\Reservation;
use App\Services\TableAvailability;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class TableController extends TenantController
{
    public function __construct(private TableAvailability $availability) {}

    /**
     * Tables with their live state: occupied (open order), reserved (a reservation holds it now) or free,
     * plus the next reservation of the day.
     */
    public function index()
    {
        $tables = DiningTable::with(['openOrder' => fn ($q) => $q->select('id', 'table_id', 'code', 'total', 'created_at', 'fired_at', 'reservation_id')])
            ->orderBy('area')->orderBy('id')->get();

        $upcoming = Reservation::whereNotNull('table_id')->whereIn('status', ['pending', 'confirmed'])
            ->whereBetween('reserved_at', [now()->subMinutes(TableAvailability::GRACE_AFTER), now()->endOfDay()])
            ->orderBy('reserved_at')->get()->groupBy('table_id');

        foreach ($tables as $t) {
            $next = $upcoming->get($t->id)?->first();
            $holding = $next && $next->reserved_at->lte(now()->addMinutes(TableAvailability::HOLD_BEFORE));
            $t->setAttribute('reservation', $next?->only(['id', 'customer_name', 'people', 'reserved_at', 'status']));
            $t->setAttribute('reserved_now', (bool) $holding);
            $t->setAttribute('status', $t->openOrder ? 'occupied' : ($holding ? 'reserved' : 'free'));
        }

        return $tables;
    }

    public function store(Request $request)
    {
        return response()->json(DiningTable::create($this->validated($request)), 201);
    }

    public function update(Request $request, $business, int $id)
    {
        $table = DiningTable::findOrFail($id);
        $table->update($this->validated($request, true));

        return $table;
    }

    public function destroy($business, int $id)
    {
        abort_if(Order::where('table_id', $id)->where('status', 'open')->exists(), 422, 'La mesa tiene una orden abierta.');
        DiningTable::findOrFail($id)->delete();

        return response()->noContent();
    }

    private function validated(Request $request, bool $partial = false): array
    {
        $req = $partial ? 'sometimes' : 'required';

        return $request->validate([
            'name' => "$req|string|max:40",
            'area' => 'nullable|string|max:40',
            'seats' => 'nullable|integer|min:1|max:99',
            'status' => ['nullable', Rule::in(['free', 'occupied', 'reserved'])],
        ]);
    }
}
