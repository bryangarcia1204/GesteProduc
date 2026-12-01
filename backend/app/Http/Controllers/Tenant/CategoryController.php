<?php

namespace App\Http\Controllers\Tenant;

use App\Models\Tenant\Category;
use Illuminate\Http\Request;

class CategoryController extends TenantController
{
    public function index()
    {
        return Category::withCount('products')->orderBy('position')->orderBy('name')->get();
    }

    public function store(Request $request)
    {
        return response()->json(Category::create($this->validated($request)), 201);
    }

    public function update(Request $request, $business, int $id)
    {
        $category = Category::findOrFail($id);
        $category->update($this->validated($request));

        return $category;
    }

    public function destroy($business, int $id)
    {
        Category::findOrFail($id)->delete();

        return response()->noContent();
    }

    private function validated(Request $request): array
    {
        return $request->validate([
            'name' => 'required|string|max:80',
            'color' => 'nullable|string|max:16',
            'position' => 'nullable|integer|min:0',
        ]);
    }
}
