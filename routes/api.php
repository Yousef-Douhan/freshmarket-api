<?php

use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\CatalogController;
use App\Http\Controllers\Api\V1\CustomerController;
use App\Http\Controllers\Api\V1\PaymentController;
use App\Http\Controllers\Api\V1\PriceController;
use App\Http\Controllers\Api\V1\ProductController;
use App\Http\Controllers\Api\V1\PurchaseController;
use App\Http\Controllers\Api\V1\SaleController;
use App\Http\Controllers\Api\V1\SupplierController;
use Illuminate\Support\Facades\Route;

/*
| كل الصلاحيات تُفحص داخل Form Requests أو بـ can: هنا.
| القراءة العامة (منتجات، عملاء، فواتير) متاحة لكل مستخدم مسجّل لأن الكاشير يحتاجها.
*/
Route::prefix('v1')->name('api.v1.')->group(function (): void {

    Route::post('auth/login', [AuthController::class, 'login'])
        ->middleware('throttle:login')
        ->name('auth.login');

    Route::middleware(['auth:sanctum', 'device.active', 'throttle:api'])->group(function (): void {
        // الحساب
        Route::get('me', [AuthController::class, 'me'])->name('me');
        Route::put('me/pin', [AuthController::class, 'setPin'])->name('me.pin');
        Route::post('auth/logout', [AuthController::class, 'logout'])->name('auth.logout');

        // الكتالوج
        Route::get('categories', [CatalogController::class, 'categories'])->name('categories.index');
        Route::get('units', [CatalogController::class, 'units'])->name('units.index');
        Route::apiResource('products', ProductController::class)->only(['index', 'show', 'store', 'update']);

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
    });
});
