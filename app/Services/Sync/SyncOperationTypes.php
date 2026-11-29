<?php

namespace App\Services\Sync;

use App\Http\Controllers\Api\V1\CashShiftController;
use App\Http\Controllers\Api\V1\CustomerController;
use App\Http\Controllers\Api\V1\ExpenseController;
use App\Http\Controllers\Api\V1\InventoryController;
use App\Http\Controllers\Api\V1\PaymentController;
use App\Http\Controllers\Api\V1\PurchaseController;
use App\Http\Controllers\Api\V1\SaleController;
use App\Http\Controllers\Api\V1\SupplierController;
use App\Models\CashShift;
use App\Models\Purchase;
use App\Models\Sale;

/**
 * العمليات التي يقبلها POST /sync/push، وكل منها يُنفَّذ عبر نفس Controller و Form Request
 * المستخدمين في الـ API العادية (نفس التحقق والصلاحيات والخدمة).
 *
 * payload = نفس Body الـ endpoint المقابل، مع إمكانية الإشارة لمستندات أُنشئت على الجهاز
 * بالـ uuid بدل الـ id (customer_uuid، sale_uuid، sale_item_uuid ...)، انظر UuidResolver.
 *
 * bind: معامل الـ Controller ← [Model, مفتاح الـ id في payload بعد الحل].
 * void: العملية إلغاء؛ إن كان المستند ملغى مسبقاً تُرفض بـ already_voided دون أثر (القسم 10.5).
 */
final class SyncOperationTypes
{
    /** @var array<string, array{controller: class-string, method: string, create?: bool, bind?: array<string, array{0: class-string, 1: string}>, void?: bool}> */
    public const TYPES = [
        'sale.create' => ['controller' => SaleController::class, 'method' => 'store', 'create' => true],
        'sale.void' => ['controller' => SaleController::class, 'method' => 'void', 'bind' => ['sale' => [Sale::class, 'sale_id']], 'void' => true],
        'sale_return.create' => ['controller' => SaleController::class, 'method' => 'storeReturn', 'create' => true, 'bind' => ['sale' => [Sale::class, 'sale_id']]],
        'payment.create' => ['controller' => PaymentController::class, 'method' => 'store', 'create' => true],
        'customer.create' => ['controller' => CustomerController::class, 'method' => 'store', 'create' => true],
        'expense.create' => ['controller' => ExpenseController::class, 'method' => 'store', 'create' => true],
        'wastage.create' => ['controller' => InventoryController::class, 'method' => 'wastage'],
        'cash_shift.open' => ['controller' => CashShiftController::class, 'method' => 'store', 'create' => true],
        'cash_shift.close' => ['controller' => CashShiftController::class, 'method' => 'close', 'bind' => ['cashShift' => [CashShift::class, 'cash_shift_id']]],
        'purchase.create' => ['controller' => PurchaseController::class, 'method' => 'store', 'create' => true],
        'purchase.void' => ['controller' => PurchaseController::class, 'method' => 'void', 'bind' => ['purchase' => [Purchase::class, 'purchase_id']], 'void' => true],
        'supplier_payment.create' => ['controller' => SupplierController::class, 'method' => 'pay', 'create' => true],
    ];

    /** @return array{controller: class-string, method: string, create?: bool, bind?: array, void?: bool}|null */
    public static function find(string $entity, string $action): ?array
    {
        return self::TYPES["{$entity}.{$action}"] ?? null;
    }
}
