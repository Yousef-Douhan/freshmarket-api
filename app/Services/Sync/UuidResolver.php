<?php

namespace App\Services\Sync;

use App\Models\SyncOperation;
use Illuminate\Support\Facades\DB;

/**
 * يحوّل مراجع الـ uuid في payload إلى معرّفات الخادم: customer_uuid ← customer_id، وهكذا، في أي عمق.
 * الجهاز لا يعرف id الخادم لمستند أنشأه دون إنترنت، فيرسل uuid الذي ولّده.
 *
 * إن لم يوجد المستند: نبحث في عمليات المزامنة المطبقة (عميل دُمج في عميل آخر بنفس الهاتف).
 * وإن لم يوجد أيضاً ← MissingDependency: العملية تُؤجَّل وتُعاد لاحقاً.
 */
final class UuidResolver
{
    /** المرجع ← [الجدول، نوع الكيان في sync_operations، هل للجدول branch_id] */
    private const REFS = [
        'customer_uuid' => ['customers', 'customer', true],
        'supplier_uuid' => ['suppliers', 'supplier', true],
        'sale_uuid' => ['sales', 'sale', true],
        'sale_item_uuid' => ['sale_items', null, false],
        'purchase_uuid' => ['purchases', 'purchase', true],
        'cash_shift_uuid' => ['cash_shifts', 'cash_shift', true],
        'expense_uuid' => ['expenses', 'expense', true],
    ];

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     *
     * @throws MissingDependency
     */
    public function resolve(array $payload, int $branchId): array
    {
        $out = [];
        foreach ($payload as $key => $value) {
            if (is_string($key) && isset(self::REFS[$key])) {
                $out[substr($key, 0, -5).'_id'] = $value === null ? null : $this->id($key, (string) $value, $branchId);

                continue;
            }
            $out[$key] = is_array($value) ? $this->resolve($value, $branchId) : $value;
        }

        return $out;
    }

    private function id(string $key, string $uuid, int $branchId): int
    {
        [$table, $entity, $hasBranch] = self::REFS[$key];

        $id = DB::table($table)
            ->where('uuid', $uuid)
            ->when($hasBranch, fn ($q) => $q->where('branch_id', $branchId))
            ->value('id');

        if ($id === null && $entity !== null) {
            $id = SyncOperation::query()
                ->where('branch_id', $branchId)
                ->where('entity', $entity)
                ->where('entity_uuid', $uuid)
                ->where('status', 'applied')
                ->value('result_id');
        }

        if ($id === null) {
            throw new MissingDependency($key, $uuid);
        }

        return (int) $id;
    }
}
