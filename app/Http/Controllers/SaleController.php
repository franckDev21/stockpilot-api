<?php

namespace App\Http\Controllers;

use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\SalePayment;
use App\Models\StockMovement;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SaleController extends Controller
{
    /**
     * Les ventes supprimées sont incluses (withTrashed) : c'est le seul moyen pour
     * qu'un poste apprenne qu'une vente a été supprimée sur l'autre. Sans ça la
     * suppression resterait invisible et la vente « reviendrait » au prochain pull.
     */
    public function index(): JsonResponse
    {
        return response()->json(
            Sale::withTrashed()->with(['items', 'payments'])->get()
        );
    }

    public function show(Sale $sale): JsonResponse
    {
        return response()->json($sale->load(['items.product', 'payments', 'customer', 'warehouse']));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'id' => 'nullable|uuid',
            'reference' => 'required|string',
            'customer_id' => 'nullable|uuid|exists:customers,id',
            'warehouse_id' => 'required|uuid|exists:warehouses,id',
            'sale_date' => 'required|date',
            'sale_type' => 'required|in:wholesale,retail',
            'total_amount_fcfa' => 'required|integer|min:0',
            'paid_amount_fcfa' => 'required|integer|min:0',
            'status' => 'required|in:pending,partial,paid',
            'notes' => 'nullable|string',
            'items' => 'required|array|min:1',
            'items.*.id' => 'nullable|uuid',
            'items.*.product_id' => 'required|uuid|exists:products,id',
            'items.*.size' => 'required|string',
            'items.*.quantity' => 'required|integer|min:1',
            'items.*.unit_price_fcfa' => 'required|integer|min:0',
            'payments' => 'nullable|array',
            'payments.*.id' => 'nullable|uuid',
            'payments.*.amount_fcfa' => 'required_with:payments|integer|min:1',
            'payments.*.payment_date' => 'required_with:payments|date',
            'payments.*.notes' => 'nullable|string',
        ]);

        return DB::transaction(function () use ($data) {
            // Les montants et le statut sont calculés par le poste (source de vérité) :
            // on les enregistre tels quels plutôt que de les recalculer, sinon les deux
            // côtés pourraient diverger sur un arrondi ou une règle qui évolue.
            $sale = Sale::create([
                'id' => $data['id'] ?? null,
                'reference' => $data['reference'],
                'customer_id' => $data['customer_id'] ?? null,
                'warehouse_id' => $data['warehouse_id'],
                'sale_date' => $data['sale_date'],
                'sale_type' => $data['sale_type'],
                'total_amount_fcfa' => $data['total_amount_fcfa'],
                'paid_amount_fcfa' => $data['paid_amount_fcfa'],
                'status' => $data['status'],
                'notes' => $data['notes'] ?? null,
            ]);

            foreach ($data['items'] as $itemData) {
                SaleItem::create([
                    'id' => $itemData['id'] ?? null,
                    'sale_id' => $sale->id,
                    'product_id' => $itemData['product_id'],
                    'size' => $itemData['size'],
                    'quantity' => $itemData['quantity'],
                    'unit_price_fcfa' => $itemData['unit_price_fcfa'],
                ]);

                // Sortie de stock — même effet de bord qu'en local (SaleService.create).
                StockMovement::create([
                    'product_id' => $itemData['product_id'],
                    'warehouse_id' => $data['warehouse_id'],
                    'size' => $itemData['size'],
                    'quantity' => -$itemData['quantity'],
                    'movement_type' => 'sale',
                    'reference_id' => $sale->id,
                    'reference_type' => 'sale',
                    'movement_date' => $data['sale_date'],
                ]);
            }

            foreach ($data['payments'] ?? [] as $paymentData) {
                SalePayment::create([
                    'id' => $paymentData['id'] ?? null,
                    'sale_id' => $sale->id,
                    'amount_fcfa' => $paymentData['amount_fcfa'],
                    'payment_date' => $paymentData['payment_date'],
                    'notes' => $paymentData['notes'] ?? null,
                ]);
            }

            return response()->json($sale->load(['items', 'payments']), 201);
        });
    }

    /**
     * Met à jour l'en-tête seulement. Les lignes ne sont jamais modifiées après coup
     * (le desktop n'offre pas l'édition d'une vente) : y toucher ici obligerait à
     * rejouer les mouvements de stock, ce que personne ne demande.
     */
    public function update(Request $request, Sale $sale): JsonResponse
    {
        $data = $request->validate([
            'paid_amount_fcfa' => 'sometimes|integer|min:0',
            'status' => 'sometimes|in:pending,partial,paid',
            'notes' => 'nullable|string',
        ]);

        $sale->update($data);

        return response()->json($sale->load(['items', 'payments']));
    }

    /**
     * Suppression logique + mouvements d'annulation, exactement comme SaleService.delete
     * côté desktop : les paires sorties du stock y sont réinjectées en 'adjustment'.
     */
    public function destroy(Sale $sale): JsonResponse
    {
        return DB::transaction(function () use ($sale) {
            foreach ($sale->items as $item) {
                StockMovement::create([
                    'product_id' => $item->product_id,
                    'warehouse_id' => $sale->warehouse_id,
                    'size' => $item->size,
                    'quantity' => $item->quantity, // +qty annule le -qty d'origine
                    'movement_type' => 'adjustment',
                    'reference_id' => $sale->id,
                    'reference_type' => 'sale',
                    'movement_date' => now()->toDateString(),
                    'notes' => 'Annulation vente',
                ]);
            }

            $sale->delete();

            return response()->json(['success' => true]);
        });
    }

    public function addPayment(Request $request, Sale $sale): JsonResponse
    {
        $data = $request->validate([
            'id' => 'nullable|uuid',
            'amount_fcfa' => 'required|integer|min:1',
            'payment_date' => 'required|date',
            'notes' => 'nullable|string',
        ]);

        $payment = SalePayment::create([
            'id' => $data['id'] ?? null,
            'sale_id' => $sale->id,
            'amount_fcfa' => $data['amount_fcfa'],
            'payment_date' => $data['payment_date'],
            'notes' => $data['notes'] ?? null,
        ]);

        return response()->json($payment, 201);
    }

    public function deletePayment(string $paymentId): JsonResponse
    {
        SalePayment::findOrFail($paymentId)->delete();

        return response()->json(['success' => true]);
    }
}
