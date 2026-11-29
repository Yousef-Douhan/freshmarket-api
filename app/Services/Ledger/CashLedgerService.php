<?php

namespace App\Services\Ledger;

use App\Enums\CashMovementType;
use App\Enums\PaymentDirection;
use App\Exceptions\BusinessRuleException;
use App\Models\CashAccount;
use App\Models\CashMovement;
use App\Models\CashShift;
use App\Models\Device;
use App\Models\User;
use App\Support\Money;
use Brick\Math\BigDecimal;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * المكان الوحيد الذي يكتب في دفتر الصندوق ويغيّر أرصدة حسابات النقد.
 */
class CashLedgerService
{
    public function post(
        CashAccount|int $account,
        PaymentDirection $direction,
        BigDecimal|string $amount,
        CashMovementType $type,
        User $actor,
        ?Device $device = null,
        ?string $sourceType = null,
        ?int $sourceId = null,
        ?CarbonInterface $at = null,
        ?string $notes = null,
    ): CashMovement {
        $amount = Money::round2($amount);

        if (! $amount->isPositive()) {
            throw new BusinessRuleException('مبلغ حركة الصندوق يجب أن يكون أكبر من صفر.');
        }

        $accountId = $account instanceof CashAccount ? $account->id : $account;

        return DB::transaction(function () use ($accountId, $direction, $amount, $type, $actor, $device, $sourceType, $sourceId, $at, $notes): CashMovement {
            $locked = CashAccount::query()->whereKey($accountId)->lockForUpdate()->firstOrFail();

            $balance = Money::of($locked->balance);
            $locked->forceFill([
                'balance' => Money::str($direction === PaymentDirection::In ? $balance->plus($amount) : $balance->minus($amount)),
            ])->save();

            return CashMovement::create([
                'branch_id' => $locked->branch_id,
                'cash_account_id' => $locked->id,
                'cash_shift_id' => $this->openShiftId($device, $locked->id),
                'direction' => $direction,
                'amount' => (string) $amount,
                'movement_type' => $type,
                'source_type' => $sourceType,
                'source_id' => $sourceId,
                'moved_at' => $at ?? now(),
                'notes' => $notes,
                'device_id' => $device?->id,
                'created_by' => $actor->id,
            ]);
        });
    }

    /** الوردية المفتوحة على هذا الجهاز لنفس الحساب، إن وجدت. */
    public function openShiftId(?Device $device, int $cashAccountId): ?int
    {
        if ($device === null) {
            return null;
        }

        return CashShift::query()
            ->where('device_id', $device->id)
            ->where('cash_account_id', $cashAccountId)
            ->where('status', 'open')
            ->value('id');
    }
}
