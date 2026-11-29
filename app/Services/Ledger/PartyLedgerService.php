<?php

namespace App\Services\Ledger;

use App\Enums\LedgerSource;
use App\Models\Customer;
use App\Models\Device;
use App\Models\PartyLedgerEntry;
use App\Models\Supplier;
use App\Models\User;
use App\Support\Money;
use Brick\Math\BigDecimal;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * المكان الوحيد الذي يكتب في دفتر الذمم ويغيّر أرصدة العملاء والموردين.
 * العميل: الرصيد = Σdebit − Σcredit (موجب = دين عليه).
 * المورد: الرصيد = Σcredit − Σdebit (موجب = مستحق له).
 */
class PartyLedgerService
{
    public function postCustomer(
        Customer $customer,
        LedgerSource $source,
        ?int $sourceId,
        BigDecimal|string $debit,
        BigDecimal|string $credit,
        string $description,
        User $actor,
        ?Device $device = null,
        ?CarbonInterface $at = null,
    ): PartyLedgerEntry {
        if ($customer->is_walk_in) {
            throw new LogicException('العميل النقدي لا يملك حساباً في دفتر الذمم.');
        }

        return $this->post($customer, $source, $sourceId, Money::round2($debit), Money::round2($credit), $description, $actor, $device, $at);
    }

    public function postSupplier(
        Supplier $supplier,
        LedgerSource $source,
        ?int $sourceId,
        BigDecimal|string $debit,
        BigDecimal|string $credit,
        string $description,
        User $actor,
        ?Device $device = null,
        ?CarbonInterface $at = null,
    ): PartyLedgerEntry {
        return $this->post($supplier, $source, $sourceId, Money::round2($debit), Money::round2($credit), $description, $actor, $device, $at);
    }

    private function post(
        Customer|Supplier $party,
        LedgerSource $source,
        ?int $sourceId,
        BigDecimal $debit,
        BigDecimal $credit,
        string $description,
        User $actor,
        ?Device $device,
        ?CarbonInterface $at,
    ): PartyLedgerEntry {
        return DB::transaction(function () use ($party, $source, $sourceId, $debit, $credit, $description, $actor, $device, $at): PartyLedgerEntry {
            $isCustomer = $party instanceof Customer;

            /** @var Customer|Supplier $locked */
            $locked = $party::query()->whereKey($party->getKey())->lockForUpdate()->firstOrFail();

            $balance = Money::of($locked->balance);
            $newBalance = $isCustomer
                ? $balance->plus($debit)->minus($credit)
                : $balance->plus($credit)->minus($debit);

            [$purchasesDelta, $paidDelta] = $this->totalsDelta($source, $debit, $credit, $isCustomer);
            $zero = BigDecimal::zero();

            $locked->forceFill([
                'balance' => Money::str($newBalance),
                'total_purchases' => Money::str(BigDecimal::max(Money::of($locked->total_purchases)->plus($purchasesDelta), $zero)),
                'total_paid' => Money::str(BigDecimal::max(Money::of($locked->total_paid)->plus($paidDelta), $zero)),
                'last_activity_at' => now(),
            ])->save();

            // حتى يرى المستدعي الرصيد الجديد دون إعادة قراءة
            $party->setRawAttributes($locked->getAttributes(), true);

            return PartyLedgerEntry::create([
                'branch_id' => $locked->branch_id,
                'customer_id' => $isCustomer ? $locked->id : null,
                'supplier_id' => $isCustomer ? null : $locked->id,
                'entry_date' => $at ?? now(),
                'source_type' => $source,
                'source_id' => $sourceId,
                'debit' => (string) $debit,
                'credit' => (string) $credit,
                'balance_after' => Money::str($newBalance),
                'description' => $description,
                'device_id' => $device?->id,
                'created_by' => $actor->id,
            ]);
        });
    }

    /**
     * تأثير القيد على «إجمالي المشتريات» و«إجمالي المدفوعات» المعروضين في ملف الطرف.
     *
     * @return array{0: BigDecimal, 1: BigDecimal}
     */
    private function totalsDelta(LedgerSource $source, BigDecimal $debit, BigDecimal $credit, bool $isCustomer): array
    {
        $zero = BigDecimal::zero();
        // للعميل: الفاتورة مدين والدفعة دائن. للمورد العكس.
        $increase = $isCustomer ? $debit : $credit;
        $decrease = $isCustomer ? $credit : $debit;

        return match ($source) {
            LedgerSource::Sale, LedgerSource::Purchase => [$increase, $zero],
            LedgerSource::SaleVoid, LedgerSource::SaleReturn,
            LedgerSource::PurchaseVoid, LedgerSource::PurchaseReturn => [$decrease->negated(), $zero],
            LedgerSource::Payment => [$zero, $decrease],
            LedgerSource::PaymentReversal => [$zero, $increase->negated()],
            LedgerSource::Opening, LedgerSource::Adjustment => [$zero, $zero],
        };
    }
}
