<?php

namespace App\Services\Sales;

use App\Enums\LedgerSource;
use App\Enums\SaleStatus;
use App\Enums\StockMovementType;
use App\Exceptions\BusinessRuleException;
use App\Models\Device;
use App\Models\Payment;
use App\Models\Sale;
use App\Models\User;
use App\Services\Inventory\StockService;
use App\Services\Ledger\PartyLedgerService;
use App\Services\Payments\PaymentService;
use App\Support\Money;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * إلغاء فاتورة بقيود عكسية (القسم 8 في المتطلبات). لا شيء يُحذف أو يُعدَّل من الحركات الأصلية.
 *
 * - المخزون: تعود الكميات بتكلفتها الأصلية في البنود، فتُلغى تكلفة البضاعة المباعة كما سُجلت.
 * - الذمم: قيد دائن بإجمالي الفاتورة (للعميل المسجل).
 * - الدفعات: cash = يُرد المدفوع من نفس حسابات النقد التي دخل إليها.
 *            account = يبقى رصيداً دائناً للعميل (غير متاح للعميل النقدي).
 */
class SaleVoidService
{
    public const REFUND_CASH = 'cash';
    public const REFUND_ACCOUNT = 'account';

    public function __construct(
        private readonly StockService $stock,
        private readonly PartyLedgerService $ledger,
        private readonly PaymentService $payments,
    ) {}

    public function void(User $actor, ?Device $device, Sale $sale, string $reason, string $refundMethod = self::REFUND_CASH): Sale
    {
        if (! $actor->can('sales.void')) {
            throw new AuthorizationException('ليست لديك صلاحية إلغاء الفواتير.');
        }

        if (blank($reason)) {
            throw new BusinessRuleException('سبب الإلغاء مطلوب.');
        }

        if (! in_array($refundMethod, [self::REFUND_CASH, self::REFUND_ACCOUNT], true)) {
            throw new BusinessRuleException('طريقة الرد غير صالحة.');
        }

        return DB::transaction(function () use ($actor, $device, $sale, $reason, $refundMethod): Sale {
            /** @var Sale $sale */
            $sale = Sale::query()->with(['items.product', 'customer'])->whereKey($sale->id)->lockForUpdate()->firstOrFail();

            if ($sale->isVoided()) {
                throw new BusinessRuleException("الفاتورة {$sale->invoice_no} ملغاة مسبقاً.");
            }
            if (Money::of($sale->returned_amount)->isPositive() || $sale->returns()->exists()) {
                throw new BusinessRuleException("الفاتورة {$sale->invoice_no} عليها مرتجع؛ أكمل بمرتجع للكميات المتبقية بدل الإلغاء.");
            }

            $customer = $sale->customer;
            if ($customer->is_walk_in && $refundMethod === self::REFUND_ACCOUNT) {
                throw new BusinessRuleException('العميل النقدي لا يملك رصيداً: المدفوع يُرد نقداً.');
            }

            $now = now();
            $label = "إلغاء فاتورة {$sale->invoice_no}";

            // 1) المخزون بالتكلفة الأصلية
            foreach ($sale->items as $item) {
                $this->stock->post(
                    $item->product, StockMovementType::SaleVoid, (string) $item->base_quantity, $actor, $device,
                    (string) $item->unit_cost, 'sale_void', $sale->id, $now, $reason,
                );
            }

            // 2) عكس قيد الفاتورة على العميل
            if (! $customer->is_walk_in) {
                $this->ledger->postCustomer(
                    $customer, LedgerSource::SaleVoid, $sale->id, '0', (string) $sale->total, $label, $actor, $device, $now,
                );
            }

            // 3) رد المدفوع من نفس حسابات النقد
            if ($refundMethod === self::REFUND_CASH) {
                $allocations = $sale->allocations()->with('payment')->get();
                foreach ($allocations as $allocation) {
                    /** @var Payment $payment */
                    $payment = $allocation->payment;
                    $this->payments->refundToCustomer(
                        $actor, $device, $customer, (string) $allocation->amount, $payment->cash_account_id,
                        'sale_void', $sale->id, "رد مبلغ - {$label}", $now,
                    );
                }
            }

            $sale->forceFill([
                'status' => SaleStatus::Voided,
                'void_reason' => $reason,
                'voided_at' => $now,
                'voided_by' => $actor->id,
            ])->save();

            return $sale->fresh(['items']);
        });
    }
}
