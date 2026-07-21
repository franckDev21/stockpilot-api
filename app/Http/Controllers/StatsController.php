<?php

namespace App\Http\Controllers;

use App\Models\OrderPayment;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\StockMovement;
use App\Models\Supplier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class StatsController extends Controller
{
    public function dashboard(): JsonResponse
    {
        $now = now();
        $todayStr = $now->toDateString();
        $monthStart = $now->copy()->startOfMonth()->toDateString();
        $lastMonthStart = $now->copy()->subMonth()->startOfMonth()->toDateString();
        $lastMonthEnd = $now->copy()->subMonth()->endOfMonth()->toDateString();

        $pendingOrdersCount = PurchaseOrder::whereIn('status', ['confirmed', 'partial'])
            ->whereNull('deleted_at')
            ->count();

        $stockByProduct = StockMovement::selectRaw(
            'stock_movements.product_id, SUM(stock_movements.quantity) as total_pairs,
             products.pairs_per_carton, products.alert_threshold'
        )
            ->join('products', 'products.id', '=', 'stock_movements.product_id')
            ->whereNull('products.deleted_at')
            ->groupBy('stock_movements.product_id', 'products.pairs_per_carton', 'products.alert_threshold')
            ->get();

        $totalStockCartons = $stockByProduct->sum(function ($row) {
            $ppc = $row->pairs_per_carton > 0 ? $row->pairs_per_carton : 12;
            return floor($row->total_pairs / $ppc);
        });

        $lowStockCount = $stockByProduct->filter(function ($row) {
            if (!$row->alert_threshold || $row->alert_threshold <= 0) return false;
            $ppc = $row->pairs_per_carton > 0 ? $row->pairs_per_carton : 12;
            return floor($row->total_pairs / $ppc) < $row->alert_threshold;
        })->count();

        return response()->json([
            'ca_today' => 0,
            'ca_this_month' => 0,
            'ca_last_month' => 0,
            'total_receivables' => 0,
            'pending_orders_count' => $pendingOrdersCount,
            'total_stock_cartons' => (int) $totalStockCartons,
            'low_stock_count' => $lowStockCount,
        ]);
    }

    public function supplierPayables(): JsonResponse
    {
        $results = PurchaseOrder::selectRaw(
            'purchase_orders.id as order_id,
             purchase_orders.reference,
             purchase_orders.supplier_id,
             suppliers.name as supplier_name,
             purchase_orders.total_cost_fcfa,
             COALESCE(SUM(order_payments.amount_fcfa), 0) as paid_amount_fcfa,
             purchase_orders.order_date,
             purchase_orders.status'
        )
            ->leftJoin('suppliers', 'suppliers.id', '=', 'purchase_orders.supplier_id')
            ->leftJoin('order_payments', 'order_payments.order_id', '=', 'purchase_orders.id')
            ->whereNull('purchase_orders.deleted_at')
            ->where('purchase_orders.status', '!=', 'cancelled')
            ->groupBy(
                'purchase_orders.id', 'purchase_orders.reference', 'purchase_orders.supplier_id',
                'suppliers.name', 'purchase_orders.total_cost_fcfa', 'purchase_orders.order_date', 'purchase_orders.status'
            )
            ->havingRaw('purchase_orders.total_cost_fcfa > COALESCE(SUM(order_payments.amount_fcfa), 0)')
            ->orderByRaw('COALESCE(SUM(order_payments.amount_fcfa), 0) ASC')
            ->get();

        return response()->json($results);
    }

    public function topProducts(Request $request): JsonResponse
    {
        $limit = (int) ($request->query('limit', 10));

        return response()->json([]);
    }

    public function stockForecast(): JsonResponse
    {
        $since = now()->subDays(30)->toDateString();

        $velocity = StockMovement::selectRaw(
            'product_id, ABS(SUM(quantity)) / 30.0 as daily_sales_rate'
        )
            ->where('movement_type', 'sale')
            ->where('movement_date', '>=', $since)
            ->groupBy('product_id')
            ->get()
            ->keyBy('product_id');

        $currentStock = StockMovement::selectRaw('product_id, SUM(quantity) as total_pairs')
            ->groupBy('product_id')
            ->get();

        $forecast = $currentStock->map(function ($row) use ($velocity) {
            $rate = $velocity->get($row->product_id)?->daily_sales_rate ?? 0;
            $daysLeft = $rate > 0 ? (int) round($row->total_pairs / $rate) : null;
            return [
                'product_id' => $row->product_id,
                'total_pairs' => (int) $row->total_pairs,
                'daily_sales_rate' => (float) $rate,
                'days_until_stockout' => $daysLeft,
            ];
        });

        return response()->json($forecast->values());
    }
}
