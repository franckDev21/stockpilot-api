<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\CustomerController;
use App\Http\Controllers\DatabaseBackupController;
use App\Http\Controllers\PurchaseOrderController;
use App\Http\Controllers\ReceptionController;
use App\Http\Controllers\SaleController;
use App\Http\Controllers\StatsController;
use App\Http\Controllers\StockController;
use App\Http\Controllers\SupplierController;
use App\Http\Controllers\SyncInventoryController;
use App\Http\Controllers\SyncPullController;
use App\Http\Controllers\SyncPushController;
use App\Http\Controllers\TransferController;
use App\Http\Controllers\WarehouseController;
use App\Http\Controllers\ProductController;
use App\Http\Middleware\EnforceTokenAbilities;
use Illuminate\Support\Facades\Route;

// ─── Public routes ────────────────────────────────────────────────────────────
Route::post('/auth/login', [AuthController::class, 'login']);
Route::get('/health', fn () => response()->json(['status' => 'ok', 'timestamp' => now()->toIso8601String()]));

// ─── Protected routes ─────────────────────────────────────────────────────────
// EnforceTokenAbilities runs *after* auth:sanctum (order matters — it inspects the
// authenticated token) and turns Sanctum abilities into a real constraint:
// GET needs `read`, any mutating verb needs `write`. Login tokens carry ['*'] and
// satisfy both; a token minted with ['read'] — e.g. the Feujio IA assistant — gets
// a 403 on writes. Applying it to the group rather than per-route means any route
// added below is covered by default.
Route::middleware(['auth:sanctum', EnforceTokenAbilities::class])->group(function () {

    // Auth
    Route::get('/auth/me', [AuthController::class, 'me']);
    Route::post('/auth/logout', [AuthController::class, 'logout']);

    // Warehouses
    Route::apiResource('warehouses', WarehouseController::class);

    // Products
    Route::get('/products/{product}/stock', [ProductController::class, 'stock']);
    Route::get('/products/{product}/carton-stats', [ProductController::class, 'cartonStats']);
    Route::apiResource('products', ProductController::class);

    // Suppliers
    Route::apiResource('suppliers', SupplierController::class);

    // Customers
    Route::get('/customers/{customer}/balance', [CustomerController::class, 'balance']);
    Route::apiResource('customers', CustomerController::class);

    // Purchase Orders
    Route::get('/purchase-orders/enriched', [PurchaseOrderController::class, 'enriched']);
    Route::post('/purchase-orders/simulate-profit', [PurchaseOrderController::class, 'simulateProfit']);
    Route::post('/purchase-orders/{purchaseOrder}/payments', [PurchaseOrderController::class, 'addPayment']);
    Route::delete('/purchase-orders/payments/{paymentId}', [PurchaseOrderController::class, 'deletePayment']);
    Route::apiResource('purchase-orders', PurchaseOrderController::class);

    // Receptions
    Route::get('/receptions/enriched', [ReceptionController::class, 'enriched']);
    Route::apiResource('receptions', ReceptionController::class)->only(['index', 'show', 'store', 'update']);

    // Transfers
    Route::apiResource('transfers', TransferController::class)->only(['index', 'show', 'store']);

    // Envoi des donnees d'un poste (bouton « Envoyer mes donnees »)
    Route::post('/sync/push', [SyncPushController::class, 'push']);
    Route::get('/sync/pull', [SyncPullController::class, 'pull']);
    // « Vérifier la synchronisation » : l'etat de reference, en leger.
    Route::get('/sync/inventory', [SyncInventoryController::class, 'inventory']);

    // Envoi de la base d'un poste (fusion multi-postes)
    Route::get('/backups/{databaseBackup}/download', [DatabaseBackupController::class, 'download']);
    Route::apiResource('backups', DatabaseBackupController::class)
        ->parameters(['backups' => 'databaseBackup'])
        ->only(['index', 'store', 'destroy']);

    // Sales
    Route::post('/sales/{sale}/payments', [SaleController::class, 'addPayment']);
    Route::delete('/sales/payments/{paymentId}', [SaleController::class, 'deletePayment']);
    Route::apiResource('sales', SaleController::class);

    // Stock
    Route::get('/stock/current', [StockController::class, 'current']);
    Route::get('/stock/movements', [StockController::class, 'movements']);
    Route::get('/stock/low', [StockController::class, 'low']);

    // Stats
    Route::get('/stats/dashboard', [StatsController::class, 'dashboard']);
    Route::get('/stats/supplier-payables', [StatsController::class, 'supplierPayables']);
    Route::get('/stats/top-products', [StatsController::class, 'topProducts']);
    Route::get('/stats/stock-forecast', [StatsController::class, 'stockForecast']);

});
