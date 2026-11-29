<?php

use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\CatalogController;
use App\Http\Controllers\Api\V1\PriceController;
use App\Http\Controllers\Api\V1\ProductController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->name('api.v1.')->group(function (): void {

    Route::post('auth/login', [AuthController::class, 'login'])
        ->middleware('throttle:login')
        ->name('auth.login');

    Route::middleware(['auth:sanctum', 'device.active', 'throttle:api'])->group(function (): void {
        Route::get('me', [AuthController::class, 'me'])->name('me');
        Route::post('auth/logout', [AuthController::class, 'logout'])->name('auth.logout');

        // الكتالوج: القراءة لكل المستخدمين، والكتابة بصلاحية products.manage (داخل Form Requests)
        Route::get('categories', [CatalogController::class, 'categories'])->name('categories.index');
        Route::get('units', [CatalogController::class, 'units'])->name('units.index');
        Route::apiResource('products', ProductController::class)->only(['index', 'show', 'store', 'update']);

        // الأسعار: بصلاحية prices.update (داخل Form Requests)
        Route::post('prices/preview', [PriceController::class, 'preview'])->name('prices.preview');
        Route::post('prices', [PriceController::class, 'apply'])->name('prices.apply');
        Route::get('product-units/{productUnit}/price-history', [PriceController::class, 'history'])
            ->middleware('can:prices.update')
            ->name('prices.history');
    });
});
