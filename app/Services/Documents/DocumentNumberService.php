<?php

namespace App\Services\Documents;

use App\Enums\DocumentType;
use App\Exceptions\BusinessRuleException;
use App\Models\Device;
use App\Models\DocumentSequence;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * ترقيم المستندات: [بادئة النوع]<كود الجهاز>-<YYMM>-<تسلسل 6 أرقام>
 * مثل: A01-2611-000123 (فاتورة)، R-A01-2611-000007 (سند قبض).
 * كود الجهاز فريد، لذلك لا يمكن لجهازين أن ينتجا نفس الرقم حتى دون إنترنت.
 */
class DocumentNumberService
{
    private const PATTERN = '/^(?<prefix>[A-Z]{1,2}-)?(?<code>[A-Z]\d{2})-(?<period>\d{4})-(?<seq>\d{6})$/';

    /** الرقم التالي لهذا الجهاز (يُستخدم عند الإنشاء على الخادم مباشرة). */
    public function next(Device $device, DocumentType $type, CarbonInterface $at): string
    {
        $period = $this->period($device, $at);

        return DB::transaction(function () use ($device, $type, $period): string {
            $sequence = $this->lockSequence($device, $type, $period);
            $sequence->last_number++;
            $sequence->save();

            return $this->format($type, $device->code, $period, $sequence->last_number);
        });
    }

    /**
     * رقم أنشأه التطبيق دون إنترنت: نتحقق أنه يخص هذا الجهاز ونفس النوع،
     * ونرفع آخر رقم محفوظ إن كان أكبر (لاستعادته عند إعادة تثبيت التطبيق).
     */
    public function confirm(Device $device, DocumentType $type, string $number): string
    {
        if (! preg_match(self::PATTERN, $number, $m)
            || ($m['prefix'] ?? '') !== $type->prefix()
            || $m['code'] !== $device->code) {
            throw new BusinessRuleException("رقم المستند \"{$number}\" لا يطابق هذا الجهاز أو نوع المستند.");
        }

        DB::transaction(function () use ($device, $type, $m): void {
            $sequence = $this->lockSequence($device, $type, $m['period']);
            $sequence->last_number = max($sequence->last_number, (int) $m['seq']);
            $sequence->save();
        });

        return $number;
    }

    private function lockSequence(Device $device, DocumentType $type, string $period): DocumentSequence
    {
        $now = now()->format('Y-m-d H:i:s.v');

        DB::table('document_sequences')->insertOrIgnore([
            'branch_id' => $device->branch_id,
            'device_id' => $device->id,
            'doc_type' => $type->value,
            'period' => $period,
            'last_number' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return DocumentSequence::query()
            ->where('device_id', $device->id)
            ->where('doc_type', $type->value)
            ->where('period', $period)
            ->lockForUpdate()
            ->firstOrFail();
    }

    /** الشهر حسب توقيت الفرع، لا UTC: فاتورة الساعة 1 فجراً بتوقيت فلسطين تتبع يومها المحلي. */
    private function period(Device $device, CarbonInterface $at): string
    {
        $timezone = $device->branch?->timezone ?? 'Asia/Hebron';

        return $at->copy()->setTimezone($timezone)->format('ym');
    }

    private function format(DocumentType $type, string $code, string $period, int $number): string
    {
        return sprintf('%s%s-%s-%06d', $type->prefix(), $code, $period, $number);
    }
}
