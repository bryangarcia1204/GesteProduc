<?php

namespace App\Http\Controllers\Tenant;

use App\Models\Tenant\Reservation;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ReservationController extends TenantController
{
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
        return response()->json(Reservation::create($this->validated($request)), 201);
    }

    public function update(Request $request, $business, int $id)
    {
        $r = Reservation::findOrFail($id);
        $r->update($this->validated($request, true));

        return $r;
    }

    public function destroy($business, int $id)
    {
        Reservation::findOrFail($id)->delete();

        return response()->noContent();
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
            'status' => ['nullable', Rule::in(['pending', 'confirmed', 'seated', 'cancelled', 'no_show'])],
            'notes' => 'nullable|string|max:500',
        ]);
    }
}
