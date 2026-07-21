<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\StockMovement;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class StockController extends Controller
{
    public function current(Request $request): JsonResponse
    {
        $query = StockMovement::selectRaw(
            'product_id, warehouse_id, size, SUM(quantity) as total_pairs'
        )->groupBy('product_id', 'warehouse_id', 'size');

        if ($warehouseId = $request->query('warehouse_id')) {
            $query->where('warehouse_id', $warehouseId);
        }

        return response()->json($query->get());
    }

    public function movements(Request $request): JsonResponse
    {
        $request->validate([
            'product_id' => 'required|uuid',
            'warehouse_id' => 'nullable|uuid',
        ]);

        $query = StockMovement::where('product_id', $request->query('product_id'));

        if ($warehouseId = $request->query('warehouse_id')) {
            $query->where('warehouse_id', $warehouseId);
        }

        return response()->json($query->orderByDesc('movement_date')->get());
    }

    public function low(): JsonResponse
    {
        $results = StockMovement::selectRaw(
            'stock_movements.product_id,
             SUM(stock_movements.quantity) as total_pairs,
             products.pairs_per_carton,
             products.alert_threshold,
             products.name as product_name,
             products.reference'
        )
            ->join('products', 'products.id', '=', 'stock_movements.product_id')
            ->whereNull('products.deleted_at')
            ->where('products.alert_threshold', '>', 0)
            ->groupBy('stock_movements.product_id', 'products.pairs_per_carton', 'products.alert_threshold', 'products.name', 'products.reference')
            ->havingRaw('FLOOR(SUM(stock_movements.quantity) / NULLIF(products.pairs_per_carton, 0)) < products.alert_threshold')
            ->get();

        return response()->json($results);
    }
}
