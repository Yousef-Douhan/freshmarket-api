<?php

use App\Http\Controllers\Api\V1\AuditLogController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\CashController;
use App\Http\Controllers\Api\V1\CashShiftController;
use App\Http\Controllers\Api\V1\CatalogController;
use App\Http\Controllers\Api\V1\CustomerController;
use App\Http\Controllers\Api\V1\DeviceController;
use App\Http\Controllers\Api\V1\ExpenseController;
use App\Http\Controllers\Api\V1\InventoryController;
use App\Http\Controllers\Api\V1\NotificationController;
use App\Http\Controllers\Api\V1\PaymentController;
use App\Http\Controllers\Api\V1\PriceController;
use App\Http\Controllers\Api\V1\ProductController;
use App\Http\Controllers\Api\V1\PurchaseController;
use App\Http\Controllers\Api\V1\ReportController;
use App\Http\Controllers\Api\V1\SaleController;
use App\Http\Controllers\Api\V1\StockCountController;
use App\Http\Controllers\Api\V1\SupplierController;
use App\Http\Controllers\Api\V1\SyncController;
use App\Http\Controllers\Api\V1\UserController;
use Illuminate\Support\Facades\Route;

/*
| كل الصلاحيات تُفحص داخل Form Requests أو بـ can: هنا.
| القراءة العامة (منتجات، عملاء، فواتير) متاحة لكل مستخدم مسجّل لأن الكاشير يحتاجها.
*/
Route::prefix('v1')->name('api.v1.')->group(function (): void {

    Route::post('auth/login', [AuthController::class, 'login'])
        ->middleware(['throttle:login', 'audit'])
        ->name('auth.login');

    Route::middleware(['auth:sanctum', 'device.active', 'throttle:api', 'audit'])->group(function (): void {
        // الحساب
        Route::get('me', [AuthController::class, 'me'])->name('me');
        Route::put('me/pin', [AuthController::class, 'setPin'])->name('me.pin');
        Route::post('auth/logout', [AuthController::class, 'logout'])->name('auth.logout');

        // الكتالوج
        Route::get('categories', [CatalogController::class, 'categories'])->name('categories.index');
        Route::get('units', [CatalogController::class, 'units'])->name('units.index');
        Route::apiResource('products', ProductController::class)->only(['index', 'show', 'store', 'update']);
        Route::post('products/{product}/image', [ProductController::class, 'uploadImage'])->name('products.image.store');
        Route::delete('products/{product}/image', [ProductController::class, 'deleteImage'])->name('products.image.destroy');

        // الأسعار
        Route::post('prices/preview', [PriceController::class, 'preview'])->name('prices.preview');
        Route::post('prices', [PriceController::class, 'apply'])->name('prices.apply');
        Route::get('product-units/{productUnit}/price-history', [PriceController::class, 'history'])
            ->middleware('can:prices.update')
            ->name('prices.history');

        // العملاء
        Route::get('customers/{customer}/statement', [CustomerController::class, 'statement'])->name('customers.statement');
        Route::apiResource('customers', CustomerController::class)->only(['index', 'show', 'store', 'update']);

        // البيع والدفعات
        Route::get('payment-methods', [PaymentController::class, 'methods'])->name('payment-methods.index');
        Route::apiResource('sales', SaleController::class)->only(['index', 'show', 'store']);
        Route::post('sales/{sale}/void', [SaleController::class, 'void'])->name('sales.void');
        Route::post('sales/{sale}/returns', [SaleController::class, 'storeReturn'])->name('sales.returns.store');
        Route::post('payments', [PaymentController::class, 'store'])->name('payments.store');

        // الموردون والمشتريات
        Route::get('suppliers/{supplier}/statement', [SupplierController::class, 'statement'])->name('suppliers.statement');
        Route::apiResource('suppliers', SupplierController::class)->only(['index', 'show', 'store', 'update']);
        Route::post('supplier-payments', [SupplierController::class, 'pay'])->name('supplier-payments.store');
        Route::apiResource('purchases', PurchaseController::class)->only(['index', 'show', 'store']);
        Route::post('purchases/{purchase}/void', [PurchaseController::class, 'void'])->name('purchases.void');

        // المخزون
        Route::get('stock', [InventoryController::class, 'index'])->name('stock.index');
        Route::get('stock/expiring', [InventoryController::class, 'expiring'])->name('stock.expiring');
        Route::get('stock/{product}/movements', [InventoryController::class, 'movements'])->name('stock.movements');
        Route::post('stock/wastage', [InventoryController::class, 'wastage'])->name('stock.wastage');
        Route::post('stock/adjustments', [InventoryController::class, 'adjust'])->name('stock.adjust');
        Route::post('stock-counts', [StockCountController::class, 'store'])->name('stock-counts.store');
        Route::get('stock-counts/{stockCount}', [StockCountController::class, 'show'])->name('stock-counts.show');
        Route::patch('stock-counts/{stockCount}/items', [StockCountController::class, 'record'])->name('stock-counts.record');
        Route::post('stock-counts/{stockCount}/approve', [StockCountController::class, 'approve'])->name('stock-counts.approve');
        Route::post('stock-counts/{stockCount}/cancel', [StockCountController::class, 'cancel'])->name('stock-counts.cancel');

        // ورديات الصندوق
        Route::get('cash-shifts/current', [CashShiftController::class, 'current'])->name('cash-shifts.current');
        Route::get('cash-shifts', [CashShiftController::class, 'index'])->name('cash-shifts.index');
        Route::post('cash-shifts', [CashShiftController::class, 'store'])->name('cash-shifts.store');
        Route::get('cash-shifts/{cashShift}', [CashShiftController::class, 'show'])->name('cash-shifts.show');
        Route::post('cash-shifts/{cashShift}/close', [CashShiftController::class, 'close'])->name('cash-shifts.close');

        // الصندوق والحسابات
        Route::get('cash-accounts', [CashController::class, 'accounts'])->name('cash-accounts.index');
        Route::post('cash-accounts/transfer', [CashController::class, 'transfer'])->name('cash-accounts.transfer');
        Route::get('cash-movements', [CashController::class, 'movements'])->name('cash-movements.index');
        Route::post('cash-movements', [CashController::class, 'store'])->name('cash-movements.store');

        // المصروفات
        Route::get('expense-categories', [ExpenseController::class, 'categories'])->name('expense-categories.index');
        Route::post('expense-categories', [ExpenseController::class, 'storeCategory'])->name('expense-categories.store');
        Route::apiResource('expenses', ExpenseController::class)->only(['index', 'show', 'store']);
        Route::post('expenses/{expense}/void', [ExpenseController::class, 'void'])->name('expenses.void');

        // لوحة التحكم والتقارير
        Route::get('dashboard', [ReportController::class, 'dashboard'])->name('dashboard');
        Route::prefix('reports')->name('reports.')->group(function (): void {
            Route::get('sales-daily', [ReportController::class, 'salesDaily'])->name('sales-daily');
            Route::get('sales-by-product', [ReportController::class, 'salesByProduct'])->name('sales-by-product');
            Route::get('sales-by-category', [ReportController::class, 'salesByCategory'])->name('sales-by-category');
            Route::get('profit-loss', [ReportController::class, 'profitLoss'])->name('profit-loss');
            Route::get('purchases', [ReportController::class, 'purchases'])->name('purchases');
            Route::get('customer-debts', [ReportController::class, 'customerDebts'])->name('customer-debts');
            Route::get('supplier-debts', [ReportController::class, 'supplierDebts'])->name('supplier-debts');
            Route::get('stock-value', [ReportController::class, 'stockValue'])->name('stock-value');
            Route::get('wastage', [ReportController::class, 'wastage'])->name('wastage');
            Route::get('price-changes', [ReportController::class, 'priceChanges'])->name('price-changes');
            Route::get('cash-flow', [ReportController::class, 'cashFlow'])->name('cash-flow');
            Route::get('expenses', [ReportController::class, 'expenses'])->name('expenses');
        });

        // المستخدمون والأجهزة (users.manage)
        Route::get('roles', [UserController::class, 'roles'])->name('roles.index');
        Route::get('users', [UserController::class, 'index'])->name('users.index');
        Route::post('users', [UserController::class, 'store'])->name('users.store');
        Route::patch('users/{user}', [UserController::class, 'update'])->name('users.update');
        Route::put('users/{user}/password', [UserController::class, 'password'])->name('users.password');
        Route::get('devices', [DeviceController::class, 'index'])->name('devices.index');
        Route::post('devices/{device}/revoke', [DeviceController::class, 'revoke'])->name('devices.revoke');
        Route::post('devices/{device}/restore', [DeviceController::class, 'restore'])->name('devices.restore');
        Route::get('audit-logs', [AuditLogController::class, 'index'])->name('audit-logs.index');

        // المزامنة مع التطبيق دون إنترنت
        Route::post('sync/push', [SyncController::class, 'push'])->name('sync.push');
        Route::get('sync/pull', [SyncController::class, 'pull'])->name('sync.pull');

        // الإشعارات
        Route::get('notifications', [NotificationController::class, 'index'])->name('notifications.index');
        Route::post('notifications/read-all', [NotificationController::class, 'markAllRead'])->name('notifications.read-all');
        Route::post('notifications/{id}/read', [NotificationController::class, 'markRead'])->name('notifications.read');
    });
});
