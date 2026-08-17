<?php

namespace App\Http\Controllers;

use App\Models\Warehouse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class WarehouseController extends Controller
{
    public function index(): JsonResponse
    {
        // withTrashed : sans les tombstones, une suppression faite sur un poste
        // resterait invisible pour l'autre, qui garderait la ligne indéfiniment.
        return response()->json(Warehouse::withTrashed()->get());
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => 'required|string|max:255',
            'type' => 'sometimes|in:warehouse,boutique',
            'address' => 'nullable|string',
            'is_default' => 'sometimes|boolean',
            'id' => 'nullable|uuid',
        ]);

        if (isset($data['id'])) {
            $warehouse = Warehouse::create($data);
        } else {
            $warehouse = Warehouse::create($data);
        }

        return response()->json($warehouse, 201);
    }

    public function show(Warehouse $warehouse): JsonResponse
    {
        return response()->json($warehouse);
    }

    public function update(Request $request, Warehouse $warehouse): JsonResponse
    {
        $data = $request->validate([
            'name' => 'sometimes|string|max:255',
            'type' => 'sometimes|in:warehouse,boutique',
            'address' => 'nullable|string',
            'is_default' => 'sometimes|boolean',
        ]);

        $warehouse->update($data);

        return response()->json($warehouse);
    }

    public function destroy(Warehouse $warehouse): JsonResponse
    {
        $warehouse->delete();

        return response()->json(['success' => true]);
    }
}
