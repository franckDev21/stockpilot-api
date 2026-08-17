<?php

namespace App\Http\Controllers;

use App\Models\CartonSizeComposition;
use App\Models\OrderPayment;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class PurchaseOrderController extends Controller
{
    public function index(): JsonResponse
    {
        // withTrashed : sans les tombstones, une suppression faite sur un poste
        // resterait invisible pour l'autre, qui garderait la commande indéfiniment.
        // (Les paiements, eux, sont supprimés en dur côté API : leur absence de la
        // liste EST la suppression — voir syncOrderPayments côté desktop.)
        return response()->json(PurchaseOrder::withTrashed()->with(['items', 'payments'])->get());
    }

    public function enriched(): JsonResponse
    {
        $orders = PurchaseOrder::with([
            'supplier',
            'items.product',
            'items.sizeCompositions',
            'payments',
        ])->get();

        $result = $orders->map(function ($order) {
            $s = $order->supplier;
            return [
                'id' => $order->id,
                'reference' => $order->reference,
                'supplier_id' => $order->supplier_id,
                'supplier_name' => $s?->name,
                'supplier_phone' => $s?->phone,
                'supplier_whatsapp' => $s?->whatsapp,
                'supplier_email' => $s?->email,
                'supplier_country' => $s?->country,
                'supplier_city' => $s?->city,
                'supplier_address' => $s?->address,
                'order_date' => $order->order_date?->format('Y-m-d'),
                'expected_delivery_date' => $order->expected_delivery_date?->format('Y-m-d'),
                'status' => $order->status,
                'product_cost_fcfa' => $order->product_cost_fcfa,
                'freight_cost_fcfa' => $order->freight_cost_fcfa,
                'customs_cost_fcfa' => $order->customs_cost_fcfa,
                'other_costs_fcfa' => $order->other_costs_fcfa,
                'total_cost_fcfa' => $order->total_cost_fcfa,
                'simulated_sale_price_per_carton_fcfa' => $order->simulated_sale_price_per_carton_fcfa,
                'notes' => $order->notes,
                'created_at' => $order->created_at,
                'items' => $order->items->map(fn ($item) => [
                    'id' => $item->id,
                    'order_id' => $item->order_id,
                    'product_id' => $item->product_id,
                    'product_name' => $item->product?->name,
                    'product_reference' => $item->product?->reference,
                    'product_image_data' => $item->product?->image_data,
                    'cartons_ordered' => $item->cartons_ordered,
                    'pairs_per_carton' => $item->pairs_per_carton,
                    'unit_cost_per_carton_fcfa' => $item->unit_cost_per_carton_fcfa,
                    'notes' => $item->notes,
                    'sizes' => $item->sizeCompositions,
                ]),
                'payments' => $order->payments->map(fn ($p) => [
                    'id' => $p->id,
                    'order_id' => $p->order_id,
                    'amount_fcfa' => $p->amount_fcfa,
                    'payment_date' => $p->payment_date?->format('Y-m-d'),
                    'type' => $p->type,
                    'notes' => $p->notes,
                    'payment_group_id' => $p->payment_group_id,
                    'created_at' => $p->created_at,
                ]),
            ];
        });

        return response()->json($result);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'id' => 'nullable|uuid',
            'supplier_id' => 'required|uuid|exists:suppliers,id',
            'order_date' => 'required|date',
            'expected_delivery_date' => 'nullable|date',
            'status' => 'sometimes|in:draft,confirmed,partial,complete,cancelled',
            'product_cost_fcfa' => 'sometimes|integer|min:0',
            'freight_cost_fcfa' => 'sometimes|integer|min:0',
            'customs_cost_fcfa' => 'sometimes|integer|min:0',
            'other_costs_fcfa' => 'sometimes|integer|min:0',
            'simulated_sale_price_per_carton_fcfa' => 'nullable|integer|min:0',
            'notes' => 'nullable|string',
            'items' => 'required|array|min:1',
            'items.*.id' => 'nullable|uuid',
            'items.*.product_id' => 'required|uuid|exists:products,id',
            'items.*.cartons_ordered' => 'required|integer|min:1',
            'items.*.pairs_per_carton' => 'required|integer|min:1',
            'items.*.unit_cost_per_carton_fcfa' => 'required|integer|min:0',
            'items.*.notes' => 'nullable|string',
            'items.*.sizes' => 'sometimes|array',
            'items.*.sizes.*.id' => 'nullable|uuid',
            'items.*.sizes.*.size' => 'required_with:items.*.sizes|string',
            'items.*.sizes.*.pairs_count' => 'required_with:items.*.sizes|integer|min:1',
        ]);

        return DB::transaction(function () use ($data, $request) {
            $totalCost = ($data['product_cost_fcfa'] ?? 0)
                + ($data['freight_cost_fcfa'] ?? 0)
                + ($data['customs_cost_fcfa'] ?? 0)
                + ($data['other_costs_fcfa'] ?? 0);

            $reference = 'CMD-' . now()->format('Y') . '-' . strtoupper(Str::random(6));

            $order = PurchaseOrder::create([
                'id' => $data['id'] ?? null,
                'supplier_id' => $data['supplier_id'],
                'reference' => $reference,
                'order_date' => $data['order_date'],
                'expected_delivery_date' => $data['expected_delivery_date'] ?? null,
                'status' => $data['status'] ?? 'confirmed',
                'product_cost_fcfa' => $data['product_cost_fcfa'] ?? 0,
                'freight_cost_fcfa' => $data['freight_cost_fcfa'] ?? 0,
                'customs_cost_fcfa' => $data['customs_cost_fcfa'] ?? 0,
                'other_costs_fcfa' => $data['other_costs_fcfa'] ?? 0,
                'total_cost_fcfa' => $totalCost,
                'simulated_sale_price_per_carton_fcfa' => $data['simulated_sale_price_per_carton_fcfa'] ?? null,
                'notes' => $data['notes'] ?? null,
            ]);

            foreach ($data['items'] as $itemData) {
                $item = PurchaseOrderItem::create([
                    'id' => $itemData['id'] ?? null,
                    'order_id' => $order->id,
                    'product_id' => $itemData['product_id'],
                    'cartons_ordered' => $itemData['cartons_ordered'],
                    'pairs_per_carton' => $itemData['pairs_per_carton'],
                    'unit_cost_per_carton_fcfa' => $itemData['unit_cost_per_carton_fcfa'],
                    'notes' => $itemData['notes'] ?? null,
                ]);

                foreach ($itemData['sizes'] ?? [] as $sizeData) {
                    CartonSizeComposition::create([
                        'id' => $sizeData['id'] ?? null,
                        'order_item_id' => $item->id,
                        'size' => $sizeData['size'],
                        'pairs_count' => $sizeData['pairs_count'],
                    ]);
                }
            }

            return response()->json($order->load(['items.sizeCompositions', 'payments', 'supplier']), 201);
        });
    }

    public function show(PurchaseOrder $purchaseOrder): JsonResponse
    {
        return response()->json($purchaseOrder->load(['items.sizeCompositions', 'payments', 'supplier']));
    }

    public function update(Request $request, PurchaseOrder $purchaseOrder): JsonResponse
    {
        $data = $request->validate([
            'supplier_id' => 'sometimes|uuid|exists:suppliers,id',
            'order_date' => 'sometimes|date',
            'expected_delivery_date' => 'nullable|date',
            'status' => 'sometimes|in:draft,confirmed,partial,complete,cancelled',
            'product_cost_fcfa' => 'sometimes|integer|min:0',
            'freight_cost_fcfa' => 'sometimes|integer|min:0',
            'customs_cost_fcfa' => 'sometimes|integer|min:0',
            'other_costs_fcfa' => 'sometimes|integer|min:0',
            'simulated_sale_price_per_carton_fcfa' => 'nullable|integer|min:0',
            'notes' => 'nullable|string',
        ]);

        if (array_intersect_key($data, array_flip(['product_cost_fcfa', 'freight_cost_fcfa', 'customs_cost_fcfa', 'other_costs_fcfa']))) {
            $data['total_cost_fcfa'] =
                ($data['product_cost_fcfa'] ?? $purchaseOrder->product_cost_fcfa)
                + ($data['freight_cost_fcfa'] ?? $purchaseOrder->freight_cost_fcfa)
                + ($data['customs_cost_fcfa'] ?? $purchaseOrder->customs_cost_fcfa)
                + ($data['other_costs_fcfa'] ?? $purchaseOrder->other_costs_fcfa);
        }

        $purchaseOrder->update($data);

        return response()->json($purchaseOrder->load(['items', 'payments']));
    }

    public function destroy(PurchaseOrder $purchaseOrder): JsonResponse
    {
        $purchaseOrder->delete();

        return response()->json(['success' => true]);
    }

    public function addPayment(Request $request, PurchaseOrder $purchaseOrder): JsonResponse
    {
        $data = $request->validate([
            'id' => 'nullable|uuid',
            'amount_fcfa' => 'required|integer|min:1',
            'payment_date' => 'required|date',
            'type' => 'required|in:deposit,balance,full',
            'notes' => 'nullable|string',
            'payment_group_id' => 'nullable|uuid',
        ]);

        $payment = OrderPayment::create([
            'id' => $data['id'] ?? null,
            'order_id' => $purchaseOrder->id,
            'amount_fcfa' => $data['amount_fcfa'],
            'payment_date' => $data['payment_date'],
            'type' => $data['type'],
            'notes' => $data['notes'] ?? null,
            'payment_group_id' => $data['payment_group_id'] ?? null,
        ]);

        return response()->json($payment, 201);
    }

    public function deletePayment(string $paymentId): JsonResponse
    {
        $payment = OrderPayment::findOrFail($paymentId);
        $payment->delete();

        return response()->json(['success' => true]);
    }

    public function simulateProfit(Request $request): JsonResponse
    {
        $data = $request->validate([
            'total_cost_fcfa' => 'required|integer|min:0',
            'total_cartons' => 'required|integer|min:1',
            'sale_price_per_carton_fcfa' => 'required|integer|min:0',
        ]);

        $totalRevenue = $data['sale_price_per_carton_fcfa'] * $data['total_cartons'];
        $grossProfit = $totalRevenue - $data['total_cost_fcfa'];
        $marginPct = $data['total_cost_fcfa'] > 0
            ? round(($grossProfit / $data['total_cost_fcfa']) * 100, 2)
            : 0;
        $costPerCarton = $data['total_cartons'] > 0
            ? (int) round($data['total_cost_fcfa'] / $data['total_cartons'])
            : 0;

        return response()->json([
            'total_revenue' => $totalRevenue,
            'gross_profit' => $grossProfit,
            'margin_pct' => $marginPct,
            'cost_per_carton' => $costPerCarton,
        ]);
    }
}
