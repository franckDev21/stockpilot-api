<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\StockMovement;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ProductController extends Controller
{
    public function index(): JsonResponse
    {
        // withTrashed : sans les tombstones, une suppression faite sur un poste
        // resterait invisible pour l'autre, qui garderait la ligne indéfiniment.
        return response()->json(Product::withTrashed()->get());
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'id' => 'nullable|uuid',
            'reference' => 'required|string|unique:products,reference',
            'name' => 'required|string|max:255',
            'brand' => 'nullable|string',
            'category' => 'nullable|string',
            'description' => 'nullable|string',
            'image_data' => 'nullable|string',
            'pairs_per_carton' => 'sometimes|integer|min:1',
            'alert_threshold' => 'sometimes|integer|min:0',
            'selling_price_per_carton' => 'sometimes|integer|min:0',
        ]);

        $product = Product::create($data);

        return response()->json($product, 201);
    }

    public function show(Product $product): JsonResponse
    {
        return response()->json($product);
    }

    public function update(Request $request, Product $product): JsonResponse
    {
        $data = $request->validate([
            'reference' => "sometimes|string|unique:products,reference,{$product->id}",
            'name' => 'sometimes|string|max:255',
            'brand' => 'nullable|string',
            'category' => 'nullable|string',
            'description' => 'nullable|string',
            'image_data' => 'nullable|string',
            'pairs_per_carton' => 'sometimes|integer|min:1',
            'alert_threshold' => 'sometimes|integer|min:0',
            'selling_price_per_carton' => 'sometimes|integer|min:0',
        ]);

        $product->update($data);

        return response()->json($product);
    }

    public function destroy(Product $product): JsonResponse
    {
        $product->delete();

        return response()->json(['success' => true]);
    }

    public function stock(Request $request, Product $product): JsonResponse
    {
        $query = StockMovement::selectRaw(
            'product_id, warehouse_id, size, SUM(quantity) as total_pairs'
        )
            ->where('product_id', $product->id)
            ->groupBy('product_id', 'warehouse_id', 'size');

        if ($request->query('warehouse_id')) {
            $query->where('warehouse_id', $request->query('warehouse_id'));
        }

        return response()->json($query->get());
    }

    public function cartonStats(Product $product): JsonResponse
    {
        $totalPairs = StockMovement::where('product_id', $product->id)
            ->sum('quantity');

        $ppc = $product->pairs_per_carton > 0 ? $product->pairs_per_carton : 12;

        return response()->json([
            'total_cartons' => (int) floor($totalPairs / $ppc),
            'total_pairs_from_cartons' => (int) $totalPairs,
        ]);
    }
}
