<?php

namespace App\Http\Controllers;

use App\Models\CartonSizeComposition;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\Reception;
use App\Models\ReceptionItem;
use App\Models\StockMovement;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ReceptionController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(Reception::with('items')->get());
    }

    public function enriched(): JsonResponse
    {
        $receptions = Reception::selectRaw(
            'receptions.id, receptions.order_id, receptions.warehouse_id, receptions.reception_date,
             receptions.notes, receptions.created_at,
             COALESCE(SUM(reception_items.cartons_received), 0) as total_cartons,
             COALESCE(SUM(reception_items.cartons_received * COALESCE(products.selling_price_per_carton, 0)), 0) as ca_estime_fcfa,
             COALESCE(SUM(reception_items.cartons_received * purchase_order_items.unit_cost_per_carton_fcfa), 0) as cout_total_fcfa'
        )
            ->leftJoin('reception_items', 'reception_items.reception_id', '=', 'receptions.id')
            ->leftJoin('purchase_order_items', 'purchase_order_items.id', '=', 'reception_items.order_item_id')
            ->leftJoin('products', 'products.id', '=', 'purchase_order_items.product_id')
            ->groupBy('receptions.id', 'receptions.order_id', 'receptions.warehouse_id', 'receptions.reception_date', 'receptions.notes', 'receptions.created_at')
            ->orderByDesc('receptions.reception_date')
            ->get();

        return response()->json($receptions);
    }

    public function show(Reception $reception): JsonResponse
    {
        return response()->json($reception->load('items.orderItem.product'));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'id' => 'nullable|uuid',
            'order_id' => 'required|uuid|exists:purchase_orders,id',
            'warehouse_id' => 'required|uuid|exists:warehouses,id',
            'reception_date' => 'required|date',
            'notes' => 'nullable|string',
            'items' => 'required|array|min:1',
            'items.*.id' => 'nullable|uuid',
            'items.*.order_item_id' => 'required|uuid|exists:purchase_order_items,id',
            'items.*.cartons_received' => 'required|integer|min:1',
        ]);

        return DB::transaction(function () use ($data) {
            $reception = Reception::create([
                'id' => $data['id'] ?? null,
                'order_id' => $data['order_id'],
                'warehouse_id' => $data['warehouse_id'],
                'reception_date' => $data['reception_date'],
                'notes' => $data['notes'] ?? null,
            ]);

            foreach ($data['items'] as $itemData) {
                ReceptionItem::create([
                    'id' => $itemData['id'] ?? null,
                    'reception_id' => $reception->id,
                    'order_item_id' => $itemData['order_item_id'],
                    'cartons_received' => $itemData['cartons_received'],
                ]);

                $orderItem = PurchaseOrderItem::findOrFail($itemData['order_item_id']);
                $sizes = CartonSizeComposition::where('order_item_id', $orderItem->id)->get();
                $unitCostFcfa = $orderItem->pairs_per_carton > 0
                    ? (int) round($orderItem->unit_cost_per_carton_fcfa / $orderItem->pairs_per_carton)
                    : 0;

                foreach ($sizes as $size) {
                    StockMovement::create([
                        'product_id' => $orderItem->product_id,
                        'warehouse_id' => $data['warehouse_id'],
                        'size' => $size->size,
                        'quantity' => $size->pairs_count * $itemData['cartons_received'],
                        'movement_type' => 'reception',
                        'reference_id' => $reception->id,
                        'reference_type' => 'reception',
                        'unit_cost_fcfa' => $unitCostFcfa,
                        'movement_date' => $data['reception_date'],
                    ]);
                }
            }

            $this->updateOrderStatus($data['order_id']);

            return response()->json($reception->load('items'), 201);
        });
    }

    private function updateOrderStatus(string $orderId): void
    {
        $order = PurchaseOrder::with('items')->findOrFail($orderId);
        $totalOrdered = $order->items->sum('cartons_ordered');

        $totalReceived = ReceptionItem::whereHas('reception', fn ($q) => $q->where('order_id', $orderId))
            ->sum('cartons_received');

        $status = match (true) {
            $totalReceived === 0 => 'confirmed',
            $totalReceived >= $totalOrdered => 'complete',
            default => 'partial',
        };

        $order->update(compact('status'));
    }
}
