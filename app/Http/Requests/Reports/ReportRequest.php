<?php

namespace App\Http\Requests\Reports;

use App\Services\Reports\ReportPeriod;
use Illuminate\Foundation\Http\FormRequest;

/**
 * فلترة التاريخ المشتركة لكل التقارير: ?from=YYYY-MM-DD&to=YYYY-MM-DD بتاريخ المحل المحلي.
 * بدونهما = اليوم. ?format=pdf|xlsx للتصدير (الافتراضي json). الصلاحية يفحصها ReportController لكل تقرير.
 */
class ReportRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'], // الترتيب والمدة يفحصهما ReportPeriod
            'category_id' => ['nullable', 'integer'],
            'product_id' => ['nullable', 'integer'],
            'supplier_id' => ['nullable', 'integer'],
            'cash_account_id' => ['nullable', 'integer'],
            'sort' => ['nullable', 'in:revenue,quantity,profit'],
            'direction' => ['nullable', 'in:asc,desc'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:500'],
            'inactive_days' => ['nullable', 'integer', 'min:1', 'max:3650'],
            'price_type' => ['nullable', 'in:sale,purchase'],
            'format' => ['nullable', 'in:json,pdf,xlsx'],
        ];
    }

    public function period(): ReportPeriod
    {
        $tz = $this->user()->branch->timezone;
        $today = now($tz)->toDateString();
        $from = $this->validated('from') ?? $this->validated('to') ?? $today;
        $to = $this->validated('to') ?? ($this->filled('from') ? $today : $from);

        return ReportPeriod::of($from, $to, $tz);
    }

    public function optionalInt(string $key): ?int
    {
        return $this->filled($key) ? (int) $this->validated($key) : null;
    }
}
