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
     * plus the next reservation of the day. A table set out of service by the owner/admin shows as such.
     */
    public function index(Request $request)
    {
        $this->availability->expireNoShows();
        $tables = DiningTable::with(['openOrder' => fn ($q) => $q->select('id', 'table_id', 'code', 'total', 'created_at', 'fired_at', 'reservation_id')])
            ->orderBy('area')->orderBy('id')->get();

        $upcoming = $this->availability->enabled()
            ? Reservation::whereNotNull('table_id')->whereIn('status', ['pending', 'confirmed'])
                ->whereBetween('reserved_at', [now()->subMinutes(TableAvailability::GRACE_AFTER), now()->endOfDay()])
                ->orderBy('reserved_at')->get()->groupBy('table_id')
            : collect();

        foreach ($tables as $t) {
            $next = $upcoming->get($t->id)?->first();
            $holding = $next && $next->reserved_at->lte(now()->addMinutes(TableAvailability::HOLD_BEFORE));
            $t->setAttribute('reservation', $next?->only(['id', 'customer_name', 'people', 'reserved_at', 'status']));
            $t->setAttribute('reserved_now', (bool) $holding);
            $t->setAttribute('out_of_service', $t->isOutOfService());
            $t->setAttribute('status', $t->openOrder ? 'occupied' : ($t->isOutOfService() ? DiningTable::OUT_OF_SERVICE : ($holding ? 'reserved' : 'free')));
        }

        return $tables;
    }

    public function store(Request $request)
    {
        $data = $this->validated($request);
        $data['status'] = ($data['status'] ?? null) === DiningTable::OUT_OF_SERVICE ? DiningTable::OUT_OF_SERVICE : 'free';

        return response()->json(DiningTable::create($data), 201);
    }

    /**
     * Only "free" and "out_of_service" are manual states; "occupied" / "reserved" are computed live
     * (accepted so that a client may send back the row it received, but they change nothing).
     */
    public function update(Request $request, $business, int $id)
    {
        $data = $this->validated($request, true);
        $status = $data['status'] ?? null;
        unset($data['status']);

        // the row lock serializes this with opening an order on the table (OrderController locks it too):
        // otherwise an order opened between the check and the write would sit on an out-of-service table
        return $this->tenantDb()->transaction(fn () => $this->applyUpdate($request, DiningTable::lockForUpdate()->findOrFail($id), $data, $status));
    }

    private function applyUpdate(Request $request, DiningTable $table, array $data, ?string $status)
    {
        $warning = null;
        if ($status === DiningTable::OUT_OF_SERVICE && ! $table->isOutOfService()) {
            $this->assertAdmin($request);
            abort_if(Order::where('table_id', $table->id)->where('status', 'open')->exists(), 422,
                'La mesa tiene una orden abierta: ciérrala o muévela antes de ponerla fuera de servicio.');
            $data['status'] = DiningTable::OUT_OF_SERVICE;
            $pending = ! $this->availability->enabled() ? 0 : Reservation::where('table_id', $table->id)->whereIn('status', ['pending', 'confirmed'])
                ->where('reserved_at', '>=', now()->subMinutes(TableAvailability::GRACE_AFTER))->count();
            if ($pending) {
                $warning = "La mesa tiene {$pending} reservación(es) pendiente(s): asígnales otra mesa en Reservaciones.";
            }
        } elseif ($status === 'free' && $table->isOutOfService()) {
            $this->assertAdmin($request);
            $data['status'] = 'free';
        }
        $table->update($data);

        return $warning ? [...$table->toArray(), 'warning' => $warning] : $table;
    }

    private function assertAdmin(Request $request): void
    {
        abort_unless(in_array($request->attributes->get('role'), ['owner', 'admin'], true), 403,
            'Solo el dueño o un administrador pueden poner una mesa fuera de servicio o devolverla al servicio.');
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
            'status' => ['nullable', Rule::in(['free', 'occupied', 'reserved', DiningTable::OUT_OF_SERVICE])],
        ]);
    }
}
