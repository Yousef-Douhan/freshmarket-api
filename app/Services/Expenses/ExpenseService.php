<?php

namespace App\Services\Expenses;

use App\Enums\CashMovementType;
use App\Enums\PaymentDirection;
use App\Exceptions\BusinessRuleException;
use App\Models\Device;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\PaymentMethod;
use App\Models\User;
use App\Services\Ledger\CashLedgerService;
use App\Support\Money;
use Brick\Math\BigDecimal;
use Carbon\CarbonInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * المصروفات التشغيلية (القسم 9).
 * التسجيل: expenses.create، ويُخصم المبلغ من حساب طريقة الدفع (حركة صندوق expense خارجة).
 * الإلغاء: cash.manage فقط، بحركة reversal داخلة. المصروف لا يُحذف ولا يُعدّل مبلغه.
 */
class ExpenseService
{
    public const RECEIPTS_DISK = 'public';

    public function __construct(private readonly CashLedgerService $cash) {}

    public function create(
        User $actor,
        ?Device $device,
        ExpenseCategory $category,
        BigDecimal|string $amount,
        PaymentMethod $method,
        ?CarbonInterface $expenseDate = null,
        ?string $description = null,
        ?UploadedFile $receipt = null,
        ?string $uuid = null,
    ): Expense {
        if (! $actor->can('expenses.create')) {
            throw new AuthorizationException('ليست لديك صلاحية تسجيل المصروفات.');
        }
        if ($uuid !== null && ($existing = Expense::query()->where('uuid', $uuid)->first()) !== null) {
            return $existing;
        }

        $amount = Money::strict($amount, 2, 'مبلغ المصروف');
        if (! $amount->isPositive()) {
            throw new BusinessRuleException('مبلغ المصروف يجب أن يكون أكبر من صفر.');
        }
        if ($category->branch_id !== $actor->branch_id || ! $category->is_active) {
            throw new BusinessRuleException('نوع المصروف غير متاح.');
        }
        if ($method->branch_id !== $actor->branch_id || ! $method->is_active) {
            throw new BusinessRuleException('طريقة الدفع غير متاحة.');
        }

        $expenseDate ??= now();
        $path = $receipt?->store('receipts/'.$expenseDate->format('Y/m'), self::RECEIPTS_DISK);
        if ($receipt !== null && $path === false) {
            throw new BusinessRuleException('تعذر حفظ صورة الإيصال.');
        }

        try {
            return DB::transaction(function () use ($actor, $device, $category, $amount, $method, $expenseDate, $description, $path, $uuid): Expense {
                $expense = Expense::create([
                    'uuid' => $uuid,
                    'branch_id' => $actor->branch_id,
                    'device_id' => $device?->id,
                    'expense_category_id' => $category->id,
                    'amount' => (string) $amount,
                    'expense_date' => $expenseDate->toDateString(),
                    'description' => $description,
                    'payment_method_id' => $method->id,
                    'cash_account_id' => $method->cash_account_id,
                    'cash_shift_id' => $this->cash->openShiftId($device, $method->cash_account_id),
                    'receipt_image_path' => $path ?: null,
                    'status' => 'posted',
                    'created_by' => $actor->id,
                ]);

                $this->cash->post(
                    $method->cash_account_id, PaymentDirection::Out, $amount, CashMovementType::Expense,
                    $actor, $device, 'expense', $expense->id, null, "مصروف: {$category->name_ar}",
                );

                return $expense;
            });
        } catch (Throwable $e) {
            // لا نترك صورة يتيمة إن فشل التسجيل.
            if ($path) {
                Storage::disk(self::RECEIPTS_DISK)->delete($path);
            }
            throw $e;
        }
    }

    public function void(User $actor, ?Device $device, Expense $expense, string $reason): Expense
    {
        if (! $actor->can('cash.manage')) {
            throw new AuthorizationException('ليست لديك صلاحية إلغاء المصروفات.');
        }

        return DB::transaction(function () use ($actor, $device, $expense, $reason): Expense {
            $expense = Expense::query()->whereKey($expense->id)->lockForUpdate()->firstOrFail();
            if ($expense->isVoided()) {
                throw new BusinessRuleException('المصروف ملغى مسبقاً.');
            }

            $this->cash->post(
                $expense->cash_account_id, PaymentDirection::In, $expense->amount, CashMovementType::Reversal,
                $actor, $device, 'expense', $expense->id, null, "إلغاء مصروف: {$reason}",
            );

            $expense->forceFill([
                'status' => 'voided',
                'void_reason' => $reason,
                'voided_at' => now(),
                'voided_by' => $actor->id,
            ])->save();

            return $expense;
        });
    }
}
