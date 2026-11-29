<?php

namespace App\Services\Cash;

use App\Enums\CashMovementType;
use App\Enums\PaymentDirection;
use App\Exceptions\BusinessRuleException;
use App\Models\CashAccount;
use App\Models\CashMovement;
use App\Models\Device;
use App\Models\User;
use App\Services\Ledger\CashLedgerService;
use App\Support\Money;
use Brick\Math\BigDecimal;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * عمليات الصندوق اليدوية (للمدير فقط - cash.manage):
 * تحويل بين حسابين، إيداع، سحب، وسحب المالك (owner_draw يظهر منفصلاً في تقرير الأرباح ولا يُعدّ مصروفاً).
 * أي عملية خارجة لا تتجاوز رصيد الحساب.
 */
class CashOperationService
{
    /** الأنواع المسموح بها في الحركة اليدوية واتجاه كل منها. */
    public const MANUAL_TYPES = [
        'deposit' => PaymentDirection::In,
        'withdrawal' => PaymentDirection::Out,
        'owner_draw' => PaymentDirection::Out,
    ];

    public function __construct(private readonly CashLedgerService $cash) {}

    /** @return array{out: CashMovement, in: CashMovement} */
    public function transfer(User $actor, ?Device $device, CashAccount $from, CashAccount $to, BigDecimal|string $amount, ?string $notes = null): array
    {
        $this->authorize($actor);
        $amount = $this->positive($amount);

        if ($from->id === $to->id) {
            throw new BusinessRuleException('لا يمكن التحويل إلى نفس الحساب.');
        }
        $this->ensureUsable($actor, $from);
        $this->ensureUsable($actor, $to);

        return DB::transaction(function () use ($actor, $device, $from, $to, $amount, $notes): array {
            $this->ensureBalance($from, $amount);
            $label = "تحويل من {$from->name_ar} إلى {$to->name_ar}".($notes ? " - {$notes}" : '');

            $out = $this->cash->post($from, PaymentDirection::Out, $amount, CashMovementType::Withdrawal, $actor, $device, 'transfer', null, null, $label);
            $in = $this->cash->post($to, PaymentDirection::In, $amount, CashMovementType::Deposit, $actor, $device, 'transfer', $out->id, null, $label); // الداخلة تشير إلى الخارجة

            return ['out' => $out, 'in' => $in];
        });
    }

    public function record(User $actor, ?Device $device, CashAccount $account, string $type, BigDecimal|string $amount, string $notes): CashMovement
    {
        $this->authorize($actor);
        $amount = $this->positive($amount);
        $direction = self::MANUAL_TYPES[$type] ?? throw new BusinessRuleException("نوع الحركة غير مسموح: {$type}.");
        $this->ensureUsable($actor, $account);

        return DB::transaction(function () use ($actor, $device, $account, $type, $amount, $notes, $direction): CashMovement {
            if ($direction === PaymentDirection::Out) {
                $this->ensureBalance($account, $amount);
            }

            return $this->cash->post($account, $direction, $amount, CashMovementType::from($type), $actor, $device, 'manual', null, null, $notes);
        });
    }

    private function authorize(User $actor): void
    {
        if (! $actor->can('cash.manage')) {
            throw new AuthorizationException('ليست لديك صلاحية عمليات الصندوق.');
        }
    }

    private function positive(BigDecimal|string $amount): BigDecimal
    {
        $amount = Money::strict($amount, 2, 'المبلغ');
        if (! $amount->isPositive()) {
            throw new BusinessRuleException('المبلغ يجب أن يكون أكبر من صفر.');
        }

        return $amount;
    }

    private function ensureUsable(User $actor, CashAccount $account): void
    {
        if ($account->branch_id !== $actor->branch_id || ! $account->is_active) {
            throw new BusinessRuleException("الحساب {$account->name_ar} غير متاح.");
        }
    }

    /** يُستدعى داخل المعاملة: يقفل الحساب ويتحقق من كفاية الرصيد. */
    private function ensureBalance(CashAccount $account, BigDecimal $amount): void
    {
        $balance = Money::of(CashAccount::query()->whereKey($account->id)->lockForUpdate()->value('balance'));
        if ($amount->isGreaterThan($balance)) {
            throw new BusinessRuleException("رصيد {$account->name_ar} ({$balance}) لا يكفي لهذه العملية.");
        }
    }
}
