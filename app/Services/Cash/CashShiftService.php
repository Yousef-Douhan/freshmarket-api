<?php

namespace App\Services\Cash;

use App\Enums\CashAccountType;
use App\Enums\CashMovementType;
use App\Enums\PaymentDirection;
use App\Exceptions\BusinessRuleException;
use App\Models\CashAccount;
use App\Models\CashMovement;
use App\Models\CashShift;
use App\Models\Device;
use App\Models\User;
use App\Services\Ledger\CashLedgerService;
use App\Support\Money;
use Brick\Math\BigDecimal;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * ورديات الصندوق (UC-10).
 *
 * الفتح: يُسجَّل المبلغ الموجود في الدرج. إن اختلف عن رصيد الحساب في النظام ولا توجد وردية أخرى
 * مفتوحة على نفس الحساب، تُسجَّل حركة opening بالفرق حتى يبقى رصيد النظام = ما في الدرج.
 *
 * الإغلاق: المتوقع = الافتتاحي + الداخل − الخارج (من حركات الوردية، دون opening و shift_difference).
 * الفرق = المعدود − المتوقع، ويُسجَّل حركة shift_difference باسم من أغلق.
 */
class CashShiftService
{
    /** حركات لا تدخل في حساب المتوقع لأنها تسويات للوردية نفسها. */
    private const EXCLUDED = [CashMovementType::Opening, CashMovementType::ShiftDifference];

    public function __construct(private readonly CashLedgerService $cash) {}

    public function open(
        User $actor,
        Device $device,
        BigDecimal|string $openingAmount,
        ?CashAccount $account = null,
        ?string $uuid = null,
        ?string $notes = null,
    ): CashShift {
        if (! $actor->can('cash.shift')) {
            throw new AuthorizationException('ليست لديك صلاحية فتح وردية.');
        }
        if ($uuid !== null && ($existing = CashShift::query()->where('uuid', $uuid)->first()) !== null) {
            return $existing;
        }

        $opening = Money::strict($openingAmount, 2, 'المبلغ الافتتاحي');
        if ($opening->isNegative()) {
            throw new BusinessRuleException('المبلغ الافتتاحي لا يكون سالباً.');
        }

        $account ??= CashAccount::query()
            ->where('branch_id', $actor->branch_id)
            ->where('type', CashAccountType::Cash)
            ->where('is_active', true)
            ->orderBy('id')
            ->firstOrFail();

        if ($account->branch_id !== $actor->branch_id || ! $account->is_active || $account->type !== CashAccountType::Cash) {
            throw new BusinessRuleException('الوردية تُفتح على حساب صندوق نقدي نشط فقط.');
        }

        try {
            return DB::transaction(function () use ($actor, $device, $opening, $account, $uuid, $notes): CashShift {
                $locked = CashAccount::query()->whereKey($account->id)->lockForUpdate()->firstOrFail();

                if (CashShift::query()->where('device_id', $device->id)->where('status', 'open')->exists()) {
                    throw new BusinessRuleException('توجد وردية مفتوحة على هذا الجهاز. أغلقها أولاً.');
                }

                $othersOpen = CashShift::query()->where('cash_account_id', $locked->id)->where('status', 'open')->exists();

                $shift = CashShift::create([
                    'uuid' => $uuid,
                    'branch_id' => $locked->branch_id,
                    'cash_account_id' => $locked->id,
                    'device_id' => $device->id,
                    'opened_by' => $actor->id,
                    'opened_at' => now(),
                    'opening_amount' => (string) $opening,
                    'notes' => $notes,
                    'status' => 'open',
                ]);

                $gap = $opening->minus(Money::of($locked->balance));
                if (! $othersOpen && ! $gap->isZero()) {
                    $this->cash->post(
                        $locked->id,
                        $gap->isPositive() ? PaymentDirection::In : PaymentDirection::Out,
                        $gap->abs(),
                        CashMovementType::Opening,
                        $actor,
                        $device,
                        'cash_shift',
                        $shift->id,
                        notes: 'تسوية رصيد الصندوق عند فتح الوردية',
                    );
                }

                return $shift;
            });
        } catch (UniqueConstraintViolationException) {
            // سباق بين طلبين متزامنين: الفهرس الفريد يمنع الوردية الثانية.
            throw new BusinessRuleException('توجد وردية مفتوحة على هذا الجهاز. أغلقها أولاً.');
        }
    }

    public function close(User $actor, CashShift $shift, BigDecimal|string $countedAmount, ?string $notes = null): CashShift
    {
        if (! $actor->can('cash.shift')) {
            throw new AuthorizationException('ليست لديك صلاحية إغلاق الوردية.');
        }
        if ($shift->opened_by !== $actor->id && ! $actor->can('cash.manage')) {
            throw new AuthorizationException('لا يغلق الوردية إلا من فتحها أو المدير.');
        }

        $counted = Money::strict($countedAmount, 2, 'المبلغ المعدود');
        if ($counted->isNegative()) {
            throw new BusinessRuleException('المبلغ المعدود لا يكون سالباً.');
        }

        return DB::transaction(function () use ($actor, $shift, $counted, $notes): CashShift {
            $shift = CashShift::query()->whereKey($shift->id)->lockForUpdate()->firstOrFail();
            if (! $shift->isOpen()) {
                throw new BusinessRuleException('الوردية مغلقة مسبقاً.');
            }

            $expected = $this->expected($shift);
            $difference = $counted->minus($expected);

            if (! $difference->isZero()) {
                // جهاز الوردية نفسه، حتى تُربط الحركة بها ولو أغلقها المدير من جهاز آخر.
                $this->cash->post(
                    $shift->cash_account_id,
                    $difference->isPositive() ? PaymentDirection::In : PaymentDirection::Out,
                    $difference->abs(),
                    CashMovementType::ShiftDifference,
                    $actor,
                    $shift->device,
                    'cash_shift',
                    $shift->id,
                    notes: $difference->isPositive() ? 'زيادة في الصندوق عند الإغلاق' : 'عجز في الصندوق عند الإغلاق',
                );
            }

            $shift->forceFill([
                'status' => 'closed',
                'closed_by' => $actor->id,
                'closed_at' => now(),
                'expected_amount' => Money::str($expected),
                'counted_amount' => (string) $counted,
                'difference' => Money::str($difference),
                'notes' => $notes ?? $shift->notes,
            ])->save();

            return $shift;
        });
    }

    /** المتوقع في الدرج الآن (أو لحظة الإغلاق). */
    public function expected(CashShift $shift): BigDecimal
    {
        $totals = $this->totals($shift);

        return Money::of($shift->opening_amount)->plus($totals['in'])->minus($totals['out']);
    }

    /**
     * ملخص الوردية لشاشة الإغلاق وتقرير الوردية.
     *
     * @return array<string, mixed>
     */
    public function summary(CashShift $shift): array
    {
        $totals = $this->totals($shift);
        $expected = $shift->isOpen()
            ? Money::of($shift->opening_amount)->plus($totals['in'])->minus($totals['out'])
            : Money::of($shift->expected_amount);

        $byType = CashMovement::query()
            ->where('cash_shift_id', $shift->id)
            ->selectRaw('movement_type, direction, COUNT(*) AS movements, SUM(amount) AS total')
            ->groupBy('movement_type', 'direction')
            ->orderBy('movement_type')
            ->get()
            ->map(fn (CashMovement $row) => [
                'type' => $row->movement_type->value,
                'direction' => $row->direction->value,
                'movements' => (int) $row->getAttribute('movements'),
                'total' => Money::str(Money::of($row->getRawOriginal('total'))),
            ])
            ->values()
            ->all();

        return [
            'opening_amount' => Money::str(Money::of($shift->opening_amount)),
            'total_in' => Money::str($totals['in']),
            'total_out' => Money::str($totals['out']),
            'expected_amount' => Money::str($expected),
            'counted_amount' => $shift->counted_amount,
            'difference' => $shift->difference,
            'by_type' => $byType,
        ];
    }

    /** @return array{in: BigDecimal, out: BigDecimal} */
    private function totals(CashShift $shift): array
    {
        $rows = CashMovement::query()
            ->where('cash_shift_id', $shift->id)
            ->whereNotIn('movement_type', array_map(fn (CashMovementType $t) => $t->value, self::EXCLUDED))
            ->selectRaw('direction, SUM(amount) AS total')
            ->groupBy('direction')
            ->pluck('total', 'direction');

        return [
            'in' => Money::of($rows[PaymentDirection::In->value] ?? null),
            'out' => Money::of($rows[PaymentDirection::Out->value] ?? null),
        ];
    }
}
