<?php

namespace App\Services\Reports\Export;

use Carbon\CarbonImmutable;

/**
 * يحوّل بيانات كل تقرير (كما تعيدها خدمات التقارير) إلى أقسام جدولية موحدة يفهمها مصدّرا PDF و Excel:
 *   ['title' => string, 'columns' => list<array{0: key, 1: label, 2: type}>, 'rows' => list<array>, 'totals' => ?array]
 *
 * أنواع الأعمدة: text, money, qty, int, percent, date, datetime, bool.
 * العمود الذي لا يظهر مفتاحه في أي صف ولا في الإجماليات يُحذف (مثل قيمة المخزون لمن لا يملك reports.financial).
 */
final class ReportTables
{
    public const TITLES = [
        'sales-daily' => 'تقرير المبيعات اليومية',
        'sales-by-product' => 'المبيعات حسب المنتج',
        'sales-by-category' => 'المبيعات حسب الفئة',
        'profit-loss' => 'الأرباح والخسائر',
        'purchases' => 'تقرير المشتريات',
        'customer-debts' => 'ديون العملاء',
        'supplier-debts' => 'ديون الموردين',
        'stock-value' => 'قيمة المخزون',
        'wastage' => 'التالف والهدر',
        'price-changes' => 'تغيّر الأسعار',
        'cash-flow' => 'حركة الصندوق',
        'expenses' => 'المصروفات',
    ];

    private const TOTAL_LABEL = 'الإجمالي';

    public function __construct(private readonly string $timezone) {}

    /**
     * @param  array<string, mixed>  $data
     * @return list<array{title: string, columns: list<array{0: string, 1: string, 2: string}>, rows: list<array<string, mixed>>, totals: ?array<string, mixed>}>
     */
    public function sections(string $report, array $data): array
    {
        $sections = match ($report) {
            'sales-daily' => [$this->section('المبيعات اليومية', [
                ['date', 'اليوم', 'date'], ['invoices_count', 'الفواتير', 'int'], ['returns_count', 'المرتجعات', 'int'],
                ['sales_total', 'المبيعات', 'money'], ['discounts', 'الخصومات', 'money'], ['returns_total', 'قيمة المرتجعات', 'money'],
                ['net_sales', 'صافي المبيعات', 'money'], ['cogs', 'تكلفة المبيعات', 'money'], ['gross_profit', 'الربح الإجمالي', 'money'],
                ['average_invoice', 'متوسط الفاتورة', 'money'],
            ], $data['days'], $data['totals'], 'date')],

            'sales-by-product' => [$this->section('المبيعات حسب المنتج', [
                ['product_name_ar', 'المنتج', 'text'], ['category_name_ar', 'الفئة', 'text'], ['unit_code', 'الوحدة', 'text'],
                ['invoices_count', 'الفواتير', 'int'], ['quantity', 'الكمية الصافية', 'qty'], ['returned_quantity', 'المرتجع', 'qty'],
                ['revenue', 'الإيراد', 'money'], ['cogs', 'التكلفة', 'money'], ['profit', 'الربح', 'money'], ['margin_percent', 'هامش الربح %', 'percent'],
            ], $data['rows'], $data['totals'], 'product_name_ar')],

            'sales-by-category' => [$this->section('المبيعات حسب الفئة', [
                ['category_name_ar', 'الفئة', 'text'], ['products_count', 'المنتجات', 'int'], ['revenue', 'الإيراد', 'money'],
                ['cogs', 'التكلفة', 'money'], ['profit', 'الربح', 'money'], ['margin_percent', 'هامش الربح %', 'percent'],
                ['share_percent', 'الحصة من المبيعات %', 'percent'],
            ], $data['rows'], $data['totals'], 'category_name_ar')],

            'profit-loss' => $this->profitLoss($data),

            'purchases' => [
                $this->section('حسب المورد', [
                    ['name', 'المورد', 'text'], ['invoices_count', 'الفواتير', 'int'], ['total', 'الإجمالي', 'money'],
                    ['paid', 'المدفوع', 'money'], ['balance_due', 'المتبقي', 'money'],
                ], $data['by_supplier'], ['invoices_count' => $data['totals']['invoices_count'], 'total' => $data['totals']['total'],
                    'paid' => $data['totals']['paid'], 'balance_due' => $data['totals']['due']], 'name'),
                $this->section('حسب المنتج', [
                    ['product_name_ar', 'المنتج', 'text'], ['unit_code', 'الوحدة', 'text'], ['quantity', 'الكمية', 'qty'],
                    ['total_cost', 'التكلفة الواصلة', 'money'], ['average_unit_cost', 'متوسط تكلفة الوحدة', 'money'],
                ], $data['by_product']),
            ],

            'customer-debts' => [$this->section('ديون العملاء', [
                ['name', 'العميل', 'text'], ['phone', 'الجوال', 'text'], ['balance', 'الدين', 'money'], ['credit_limit', 'سقف الدين', 'money'],
                ['over_limit', 'تجاوز السقف', 'bool'], ['total_purchases', 'إجمالي المشتريات', 'money'], ['total_paid', 'إجمالي المدفوع', 'money'],
                ['days_since_activity', 'أيام منذ آخر تعامل', 'int'],
            ], $data['rows'], ['balance' => $data['totals']['total_debt']], 'name')],

            'supplier-debts' => [$this->section('ديون الموردين', [
                ['name', 'المورد', 'text'], ['phone', 'الجوال', 'text'], ['balance', 'المستحق له', 'money'],
                ['total_purchases', 'إجمالي المشتريات', 'money'], ['total_paid', 'إجمالي المدفوع', 'money'],
                ['days_since_activity', 'أيام منذ آخر تعامل', 'int'],
            ], $data['rows'], ['balance' => $data['totals']['total_debt']], 'name')],

            'stock-value' => [$this->section('المخزون حسب الفئة', [
                ['category_name_ar', 'الفئة', 'text'], ['products_count', 'المنتجات', 'int'], ['stock_value', 'القيمة بالتكلفة', 'money'],
                ['low_count', 'منخفض', 'int'], ['out_of_stock_count', 'نافد', 'int'], ['negative_count', 'سالب', 'int'],
            ], $data['categories'], $data['totals'], 'category_name_ar')],

            'wastage' => [
                $this->section('حسب السبب', [
                    ['reason_ar', 'السبب', 'text'], ['records_count', 'السجلات', 'int'], ['total_cost', 'قيمة الخسارة', 'money'],
                ], $data['by_reason'], ['total_cost' => $data['totals']['total_cost']], 'reason_ar'),
                $this->section('حسب المنتج', [
                    ['product_name_ar', 'المنتج', 'text'], ['unit_code', 'الوحدة', 'text'], ['records_count', 'السجلات', 'int'],
                    ['quantity', 'الكمية', 'qty'], ['total_cost', 'قيمة الخسارة', 'money'],
                ], $data['by_product'], ['total_cost' => $data['totals']['total_cost']], 'product_name_ar'),
            ],

            'price-changes' => [$this->section('تغييرات الأسعار', [
                ['effective_from', 'التاريخ', 'datetime'], ['product_name_ar', 'المنتج', 'text'], ['unit_code', 'الوحدة', 'text'],
                ['old_price', 'السعر القديم', 'money'], ['new_price', 'السعر الجديد', 'money'], ['change', 'التغيير', 'money'],
                ['change_percent', 'التغيير %', 'percent'], ['reason', 'السبب', 'text'], ['changed_by', 'بواسطة', 'text'],
            ], $data['rows'])],

            'cash-flow' => [
                $this->section('الحسابات', [
                    ['name_ar', 'الحساب', 'text'], ['opening_balance', 'رصيد أول الفترة', 'money'], ['total_in', 'الداخل', 'money'],
                    ['total_out', 'الخارج', 'money'], ['closing_balance', 'رصيد آخر الفترة', 'money'],
                ], $data['accounts'], ['opening_balance' => $data['totals']['opening'], 'total_in' => $data['totals']['in'],
                    'total_out' => $data['totals']['out'], 'closing_balance' => $data['totals']['closing']], 'name_ar'),
                $this->section('الورديات', [
                    ['opened_at', 'الفتح', 'datetime'], ['closed_at', 'الإغلاق', 'datetime'], ['opened_by', 'الكاشير', 'text'],
                    ['opening_amount', 'الافتتاحي', 'money'], ['expected_amount', 'المتوقع', 'money'],
                    ['counted_amount', 'المعدود', 'money'], ['difference', 'الفرق', 'money'],
                ], $data['shifts'], ['difference' => $data['shifts_total_difference']], 'opened_by'),
            ],

            'expenses' => [
                $this->section('حسب النوع', [
                    ['category_name_ar', 'النوع', 'text'], ['count', 'العدد', 'int'], ['total', 'المبلغ', 'money'],
                ], $data['by_category'], $data['totals'], 'category_name_ar'),
                $this->section('التفاصيل', [
                    ['expense_date', 'التاريخ', 'date'], ['category_name_ar', 'النوع', 'text'], ['amount', 'المبلغ', 'money'],
                    ['description', 'الوصف', 'text'], ['payment_method_name_ar', 'طريقة الدفع', 'text'], ['created_by', 'بواسطة', 'text'],
                ], $data['items']),
            ],
        };

        return array_map(fn (array $s) => $this->dropMissingColumns($s), $sections);
    }

    /** قيمة الخلية كما تُعرض (نص). الأرقام تبقى نصوصاً عشرية كما أعادها التقرير. */
    public function display(mixed $value, string $type): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        return match ($type) {
            'bool' => $value ? 'نعم' : 'لا',
            'percent' => $value.'%',
            'datetime' => CarbonImmutable::parse((string) $value)->setTimezone($this->timezone)->format('Y-m-d H:i'),
            default => (string) $value,
        };
    }

    /** @return list<array<string, mixed>> */
    private function profitLoss(array $d): array
    {
        $lines = [
            ['إجمالي المبيعات', $d['sales_total']],
            ['المرتجعات', $this->negate($d['returns_total'])],
            ['صافي المبيعات', $d['net_sales']],
            ['تكلفة البضاعة المباعة', $this->negate($d['cogs'])],
            ['الربح الإجمالي', $d['gross_profit']],
            ['التالف والهدر', $this->negate($d['wastage_cost'])],
            ['فروقات الجرد', $d['stock_count_differences']],
            ['تسويات المخزون', $d['stock_manual_adjustments']],
            ['المصروفات التشغيلية', $this->negate($d['expenses_total'])],
            ['فروقات الصندوق', $d['cash_differences']],
            ['صافي الربح', $d['net_profit']],
            ['هامش الربح الصافي', $d['net_margin_percent'] === null ? null : $d['net_margin_percent'].'%'],
            ['سحب المالك (للمعلومة)', $d['owner_draws']],
        ];

        $sections = [$this->section('قائمة الأرباح والخسائر',
            [['label', 'البند', 'text'], ['value', 'المبلغ', 'text']],
            array_map(fn (array $l) => ['label' => $l[0], 'value' => $l[1]], $lines))];

        $sections[] = $this->section('المصروفات حسب النوع', [
            ['category_name_ar', 'النوع', 'text'], ['count', 'العدد', 'int'], ['total', 'المبلغ', 'money'],
        ], $d['expenses_by_category'], ['total' => $d['expenses_total']], 'category_name_ar');

        if (isset($d['balances'])) {
            $sections[] = $this->section('الأرصدة الحالية', [['label', 'البند', 'text'], ['value', 'المبلغ', 'money']], [
                ['label' => 'قيمة المخزون', 'value' => $d['balances']['stock_value']],
                ['label' => 'ديون العملاء (لنا)', 'value' => $d['balances']['receivables']],
                ['label' => 'ديون الموردين (علينا)', 'value' => $d['balances']['payables']],
            ]);
        }

        return $sections;
    }

    /** "5.00" ← "-5.00" ، "0.00" يبقى "0.00" */
    private function negate(string $value): string
    {
        if ($value === '0.00') {
            return $value;
        }

        return str_starts_with($value, '-') ? substr($value, 1) : '-'.$value;
    }

    /**
     * @param  list<array{0: string, 1: string, 2: string}>  $columns
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, mixed>|null  $totals
     */
    private function section(string $title, array $columns, array $rows, ?array $totals = null, ?string $labelColumn = null): array
    {
        if ($totals !== null && $labelColumn !== null) {
            $totals[$labelColumn] = self::TOTAL_LABEL;
        }

        return ['title' => $title, 'columns' => $columns, 'rows' => $rows, 'totals' => $totals];
    }

    private function dropMissingColumns(array $section): array
    {
        if ($section['rows'] === []) {
            return $section;
        }

        $section['columns'] = array_values(array_filter($section['columns'], function (array $col) use ($section): bool {
            foreach ($section['rows'] as $row) {
                if (array_key_exists($col[0], $row)) {
                    return true;
                }
            }

            return $section['totals'] !== null && array_key_exists($col[0], $section['totals']);
        }));

        return $section;
    }
}
