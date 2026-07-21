<?php

namespace App\Http\Controllers;

use App\Models\StockMovement;
use App\Models\Transfer;
use App\Models\TransferItem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class TransferController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(Transfer::with('items')->get());
    }

    public function show(Transfer $transfer): JsonResponse
    {
        return response()->json($transfer->load(['items.product', 'fromWarehouse', 'toWarehouse']));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'id' => 'nullable|uuid',
            'from_warehouse_id' => 'required|uuid|exists:warehouses,id',
            'to_warehouse_id' => 'required|uuid|exists:warehouses,id|different:from_warehouse_id',
            'transfer_date' => 'required|date',
            'notes' => 'nullable|string',
            'items' => 'required|array|min:1',
            'items.*.id' => 'nullable|uuid',
            'items.*.product_id' => 'required|uuid|exists:products,id',
            'items.*.size' => 'required|string',
            'items.*.pairs_count' => 'required|integer|min:1',
        ]);

        return DB::transaction(function () use ($data) {
            $transfer = Transfer::create([
                'id' => $data['id'] ?? null,
                'from_warehouse_id' => $data['from_warehouse_id'],
                'to_warehouse_id' => $data['to_warehouse_id'],
                'transfer_date' => $data['transfer_date'],
                'notes' => $data['notes'] ?? null,
            ]);

            foreach ($data['items'] as $itemData) {
                TransferItem::create([
                    'id' => $itemData['id'] ?? null,
                    'transfer_id' => $transfer->id,
                    'product_id' => $itemData['product_id'],
                    'size' => $itemData['size'],
                    'pairs_count' => $itemData['pairs_count'],
                ]);

                StockMovement::create([
                    'product_id' => $itemData['product_id'],
                    'warehouse_id' => $data['from_warehouse_id'],
                    'size' => $itemData['size'],
                    'quantity' => -$itemData['pairs_count'],
                    'movement_type' => 'transfer_out',
                    'reference_id' => $transfer->id,
                    'reference_type' => 'transfer',
                    'movement_date' => $data['transfer_date'],
                ]);

                StockMovement::create([
                    'product_id' => $itemData['product_id'],
                    'warehouse_id' => $data['to_warehouse_id'],
                    'size' => $itemData['size'],
                    'quantity' => $itemData['pairs_count'],
                    'movement_type' => 'transfer_in',
                    'reference_id' => $transfer->id,
                    'reference_type' => 'transfer',
                    'movement_date' => $data['transfer_date'],
                ]);
            }

            return response()->json($transfer->load('items'), 201);
        });
    }
}
