<?php

namespace App\Http\Controllers\Tenant;

use App\Models\Tenant\DiningTable;
use App\Models\Tenant\Order;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class TableController extends TenantController
{
    public function index()
    {
        return DiningTable::with(['openOrder' => fn ($q) => $q->select('id', 'table_id', 'code', 'total', 'created_at', 'fired_at')])
            ->orderBy('area')->orderBy('id')->get();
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
