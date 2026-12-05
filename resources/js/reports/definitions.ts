/**
 * تعريف التقارير الاثني عشر للواجهة. الأعمدة نسخة من app/Services/Reports/Export/ReportTables.php
 * حتى يطابق الجدول على الشاشة ملف PDF و Excel حرفياً.
 */

export type ColumnType = 'text' | 'money' | 'qty' | 'int' | 'percent' | 'date' | 'datetime' | 'bool';
export type Column = [key: string, label: string, type: ColumnType];
export type Row = Record<string, unknown>;
export type ReportData = Record<string, unknown>;

export interface Section {
  title: string;
  columns: Column[];
  rows: Row[];
  totals: Row | null;
}

export interface Kpi {
  label: string;
  value: unknown;
  type: ColumnType;
  tone?: 'good' | 'bad' | 'auto';
}

export type ReportKey =
  | 'sales-daily'
  | 'sales-by-product'
  | 'sales-by-category'
  | 'profit-loss'
  | 'purchases'
  | 'customer-debts'
  | 'supplier-debts'
  | 'stock-value'
  | 'wastage'
  | 'price-changes'
  | 'cash-flow'
  | 'expenses';

export interface ReportDef {
  key: ReportKey;
  title: string;
  description: string;
  group: 'sales' | 'money' | 'stock';
  /** false = لحظي، لا يتأثر بالتاريخ */
  usesPeriod: boolean;
  /** reports.financial فقط، أو reports.stock يكفي */
  permission: 'financial' | 'stock';
  kpis(data: ReportData): Kpi[];
  sections(data: ReportData): Section[];
}

const TOTAL_LABEL = 'الإجمالي';

function section(title: string, columns: Column[], rows: unknown, totals?: Row | null, labelColumn?: string): Section {
  const list = Array.isArray(rows) ? (rows as Row[]) : [];
  let t: Row | null = totals ? { ...totals } : null;
  if (t && labelColumn) t[labelColumn] = TOTAL_LABEL;
  // العمود الذي لا يظهر مفتاحه في أي صف ولا في الإجماليات يُحذف (مثل القيمة لمن لا يملك الصلاحية المالية)
  const cols =
    list.length === 0
      ? columns
      : columns.filter(([key]) => list.some((r) => key in r) || (t !== null && key in t));
  if (t && Object.keys(t).length === 0) t = null;
  return { title, columns: cols, rows: list, totals: t };
}

const obj = (v: unknown): Row => (v && typeof v === 'object' ? (v as Row) : {});
const negate = (v: unknown): string => {
  const s = String(v ?? '0.00');
  if (s === '0.00') return s;
  return s.startsWith('-') ? s.slice(1) : `-${s}`;
};

export const REPORTS: ReportDef[] = [
  {
    key: 'sales-daily',
    title: 'المبيعات اليومية',
    description: 'الفواتير والمبيعات والربح لكل يوم.',
    group: 'sales',
    usesPeriod: true,
    permission: 'financial',
    kpis: (d) => {
      const t = obj(d.totals);
      return [
        { label: 'صافي المبيعات', value: t.net_sales, type: 'money' },
        { label: 'الربح الإجمالي', value: t.gross_profit, type: 'money', tone: 'auto' },
        { label: 'الفواتير', value: t.invoices_count, type: 'int' },
        { label: 'متوسط الفاتورة', value: t.average_invoice, type: 'money' },
      ];
    },
    sections: (d) => [
      section(
        'المبيعات اليومية',
        [
          ['date', 'اليوم', 'date'],
          ['invoices_count', 'الفواتير', 'int'],
          ['returns_count', 'المرتجعات', 'int'],
          ['sales_total', 'المبيعات', 'money'],
          ['discounts', 'الخصومات', 'money'],
          ['returns_total', 'قيمة المرتجعات', 'money'],
          ['net_sales', 'صافي المبيعات', 'money'],
          ['cogs', 'تكلفة المبيعات', 'money'],
          ['gross_profit', 'الربح الإجمالي', 'money'],
          ['average_invoice', 'متوسط الفاتورة', 'money'],
        ],
        d.days,
        obj(d.totals),
        'date',
      ),
    ],
  },
  {
    key: 'sales-by-product',
    title: 'المبيعات حسب المنتج',
    description: 'أكثر المنتجات بيعاً وربحاً.',
    group: 'sales',
    usesPeriod: true,
    permission: 'financial',
    kpis: (d) => {
      const t = obj(d.totals);
      return [
        { label: 'الإيراد', value: t.revenue, type: 'money' },
        { label: 'التكلفة', value: t.cogs, type: 'money' },
        { label: 'الربح', value: t.profit, type: 'money', tone: 'auto' },
        { label: 'هامش الربح', value: t.margin_percent, type: 'percent' },
      ];
    },
    sections: (d) => [
      section(
        'المبيعات حسب المنتج',
        [
          ['product_name_ar', 'المنتج', 'text'],
          ['category_name_ar', 'الفئة', 'text'],
          ['unit_code', 'الوحدة', 'text'],
          ['invoices_count', 'الفواتير', 'int'],
          ['quantity', 'الكمية الصافية', 'qty'],
          ['returned_quantity', 'المرتجع', 'qty'],
          ['revenue', 'الإيراد', 'money'],
          ['cogs', 'التكلفة', 'money'],
          ['profit', 'الربح', 'money'],
          ['margin_percent', 'هامش الربح %', 'percent'],
        ],
        d.rows,
        obj(d.totals),
        'product_name_ar',
      ),
    ],
  },
  {
    key: 'sales-by-category',
    title: 'المبيعات حسب الفئة',
    description: 'حصة الخضروات والفواكه والورقيات من المبيعات.',
    group: 'sales',
    usesPeriod: true,
    permission: 'financial',
    kpis: (d) => {
      const t = obj(d.totals);
      return [
        { label: 'الإيراد', value: t.revenue, type: 'money' },
        { label: 'الربح', value: t.profit, type: 'money', tone: 'auto' },
        { label: 'هامش الربح', value: t.margin_percent, type: 'percent' },
      ];
    },
    sections: (d) => [
      section(
        'المبيعات حسب الفئة',
        [
          ['category_name_ar', 'الفئة', 'text'],
          ['products_count', 'المنتجات', 'int'],
          ['revenue', 'الإيراد', 'money'],
          ['cogs', 'التكلفة', 'money'],
          ['profit', 'الربح', 'money'],
          ['margin_percent', 'هامش الربح %', 'percent'],
          ['share_percent', 'الحصة من المبيعات %', 'percent'],
        ],
        d.rows,
        obj(d.totals),
        'category_name_ar',
      ),
    ],
  },
  {
    key: 'profit-loss',
    title: 'الأرباح والخسائر',
    description: 'من صافي المبيعات حتى صافي الربح بعد الهدر والمصروفات.',
    group: 'money',
    usesPeriod: true,
    permission: 'financial',
    kpis: (d) => [
      { label: 'صافي المبيعات', value: d.net_sales, type: 'money' },
      { label: 'الربح الإجمالي', value: d.gross_profit, type: 'money', tone: 'auto' },
      { label: 'المصروفات', value: d.expenses_total, type: 'money' },
      { label: 'صافي الربح', value: d.net_profit, type: 'money', tone: 'auto' },
    ],
    sections: (d) => {
      const lines: [string, unknown][] = [
        ['إجمالي المبيعات', d.sales_total],
        ['المرتجعات', negate(d.returns_total)],
        ['صافي المبيعات', d.net_sales],
        ['تكلفة البضاعة المباعة', negate(d.cogs)],
        ['الربح الإجمالي', d.gross_profit],
        ['التالف والهدر', negate(d.wastage_cost)],
        ['فروقات الجرد', d.stock_count_differences],
        ['تسويات المخزون', d.stock_manual_adjustments],
        ['المصروفات التشغيلية', negate(d.expenses_total)],
        ['فروقات الصندوق', d.cash_differences],
        ['صافي الربح', d.net_profit],
        ['سحب المالك (للمعلومة)', d.owner_draws],
      ];
      const out = [
        section(
          'قائمة الأرباح والخسائر',
          [
            ['label', 'البند', 'text'],
            ['value', 'المبلغ', 'money'],
          ],
          lines.map(([label, value]) => ({ label, value })),
        ),
        section(
          'المصروفات حسب النوع',
          [
            ['category_name_ar', 'النوع', 'text'],
            ['count', 'العدد', 'int'],
            ['total', 'المبلغ', 'money'],
          ],
          d.expenses_by_category,
          { total: d.expenses_total },
          'category_name_ar',
        ),
      ];
      if (d.balances) {
        const b = obj(d.balances);
        out.push(
          section(
            'الأرصدة الحالية',
            [
              ['label', 'البند', 'text'],
              ['value', 'المبلغ', 'money'],
            ],
            [
              { label: 'قيمة المخزون', value: b.stock_value },
              { label: 'ديون العملاء (لنا)', value: b.receivables },
              { label: 'ديون الموردين (علينا)', value: b.payables },
            ],
          ),
        );
      }
      return out;
    },
  },
  {
    key: 'purchases',
    title: 'المشتريات',
    description: 'المشتريات حسب المورد وحسب المنتج.',
    group: 'money',
    usesPeriod: true,
    permission: 'financial',
    kpis: (d) => {
      const t = obj(d.totals);
      return [
        { label: 'إجمالي المشتريات', value: t.total, type: 'money' },
        { label: 'المدفوع', value: t.paid, type: 'money' },
        { label: 'المتبقي للموردين', value: t.due, type: 'money', tone: 'bad' },
        { label: 'الفواتير', value: t.invoices_count, type: 'int' },
      ];
    },
    sections: (d) => {
      const t = obj(d.totals);
      return [
        section(
          'حسب المورد',
          [
            ['name', 'المورد', 'text'],
            ['invoices_count', 'الفواتير', 'int'],
            ['total', 'الإجمالي', 'money'],
            ['paid', 'المدفوع', 'money'],
            ['balance_due', 'المتبقي', 'money'],
          ],
          d.by_supplier,
          { invoices_count: t.invoices_count, total: t.total, paid: t.paid, balance_due: t.due },
          'name',
        ),
        section(
          'حسب المنتج',
          [
            ['product_name_ar', 'المنتج', 'text'],
            ['unit_code', 'الوحدة', 'text'],
            ['quantity', 'الكمية', 'qty'],
            ['total_cost', 'التكلفة الواصلة', 'money'],
            ['average_unit_cost', 'متوسط تكلفة الوحدة', 'money'],
          ],
          d.by_product,
        ),
      ];
    },
  },
  {
    key: 'customer-debts',
    title: 'ديون العملاء',
    description: 'من عليه دين الآن، ومن تجاوز سقفه.',
    group: 'money',
    usesPeriod: false,
    permission: 'financial',
    kpis: (d) => {
      const t = obj(d.totals);
      return [
        { label: 'إجمالي الديون', value: t.total_debt, type: 'money', tone: 'bad' },
        { label: 'عدد المدينين', value: t.customers_count, type: 'int' },
        { label: 'تجاوزوا السقف', value: t.over_limit_count, type: 'int' },
      ];
    },
    sections: (d) => [
      section(
        'ديون العملاء',
        [
          ['name', 'العميل', 'text'],
          ['phone', 'الجوال', 'text'],
          ['balance', 'الدين', 'money'],
          ['credit_limit', 'سقف الدين', 'money'],
          ['over_limit', 'تجاوز السقف', 'bool'],
          ['total_purchases', 'إجمالي المشتريات', 'money'],
          ['total_paid', 'إجمالي المدفوع', 'money'],
          ['days_since_activity', 'أيام منذ آخر تعامل', 'int'],
        ],
        d.rows,
        { balance: obj(d.totals).total_debt },
        'name',
      ),
    ],
  },
  {
    key: 'supplier-debts',
    title: 'ديون الموردين',
    description: 'المستحق لكل مورد الآن.',
    group: 'money',
    usesPeriod: false,
    permission: 'financial',
    kpis: (d) => [
      { label: 'المستحق للموردين', value: obj(d.totals).total_debt, type: 'money', tone: 'bad' },
      { label: 'عدد الموردين', value: obj(d.totals).suppliers_count, type: 'int' },
    ],
    sections: (d) => [
      section(
        'ديون الموردين',
        [
          ['name', 'المورد', 'text'],
          ['phone', 'الجوال', 'text'],
          ['balance', 'المستحق له', 'money'],
          ['total_purchases', 'إجمالي المشتريات', 'money'],
          ['total_paid', 'إجمالي المدفوع', 'money'],
          ['days_since_activity', 'أيام منذ آخر تعامل', 'int'],
        ],
        d.rows,
        { balance: obj(d.totals).total_debt },
        'name',
      ),
    ],
  },
  {
    key: 'cash-flow',
    title: 'حركة الصندوق',
    description: 'الداخل والخارج لكل حساب، وفروقات الورديات.',
    group: 'money',
    usesPeriod: true,
    permission: 'financial',
    kpis: (d) => {
      const t = obj(d.totals);
      return [
        { label: 'رصيد أول الفترة', value: t.opening, type: 'money' },
        { label: 'الداخل', value: t.in, type: 'money', tone: 'good' },
        { label: 'الخارج', value: t.out, type: 'money', tone: 'bad' },
        { label: 'رصيد آخر الفترة', value: t.closing, type: 'money' },
      ];
    },
    sections: (d) => {
      const t = obj(d.totals);
      return [
        section(
          'الحسابات',
          [
            ['name_ar', 'الحساب', 'text'],
            ['opening_balance', 'رصيد أول الفترة', 'money'],
            ['total_in', 'الداخل', 'money'],
            ['total_out', 'الخارج', 'money'],
            ['closing_balance', 'رصيد آخر الفترة', 'money'],
          ],
          d.accounts,
          { opening_balance: t.opening, total_in: t.in, total_out: t.out, closing_balance: t.closing },
          'name_ar',
        ),
        section(
          'الورديات',
          [
            ['opened_at', 'الفتح', 'datetime'],
            ['closed_at', 'الإغلاق', 'datetime'],
            ['opened_by', 'الكاشير', 'text'],
            ['opening_amount', 'الافتتاحي', 'money'],
            ['expected_amount', 'المتوقع', 'money'],
            ['counted_amount', 'المعدود', 'money'],
            ['difference', 'الفرق', 'money'],
          ],
          d.shifts,
          { difference: d.shifts_total_difference },
          'opened_by',
        ),
      ];
    },
  },
  {
    key: 'expenses',
    title: 'المصروفات',
    description: 'المصروفات حسب النوع وبالتفصيل.',
    group: 'money',
    usesPeriod: true,
    permission: 'financial',
    kpis: (d) => {
      const t = obj(d.totals);
      return [
        { label: 'إجمالي المصروفات', value: t.total, type: 'money', tone: 'bad' },
        { label: 'العدد', value: t.count, type: 'int' },
      ];
    },
    sections: (d) => [
      section(
        'حسب النوع',
        [
          ['category_name_ar', 'النوع', 'text'],
          ['count', 'العدد', 'int'],
          ['total', 'المبلغ', 'money'],
        ],
        d.by_category,
        obj(d.totals),
        'category_name_ar',
      ),
      section(
        'التفاصيل',
        [
          ['expense_date', 'التاريخ', 'date'],
          ['category_name_ar', 'النوع', 'text'],
          ['amount', 'المبلغ', 'money'],
          ['description', 'الوصف', 'text'],
          ['payment_method_name_ar', 'طريقة الدفع', 'text'],
          ['created_by', 'بواسطة', 'text'],
        ],
        d.items,
      ),
    ],
  },
  {
    key: 'stock-value',
    title: 'قيمة المخزون',
    description: 'قيمة البضاعة بالتكلفة الآن، والمنخفض والنافد.',
    group: 'stock',
    usesPeriod: false,
    permission: 'stock',
    kpis: (d) => {
      const t = obj(d.totals);
      return [
        { label: 'القيمة بالتكلفة', value: t.stock_value, type: 'money' },
        { label: 'المنتجات', value: t.products_count, type: 'int' },
        { label: 'منخفض', value: t.low_count, type: 'int' },
        { label: 'نافد', value: t.out_of_stock_count, type: 'int', tone: 'bad' },
      ];
    },
    sections: (d) => [
      section(
        'المخزون حسب الفئة',
        [
          ['category_name_ar', 'الفئة', 'text'],
          ['products_count', 'المنتجات', 'int'],
          ['stock_value', 'القيمة بالتكلفة', 'money'],
          ['low_count', 'منخفض', 'int'],
          ['out_of_stock_count', 'نافد', 'int'],
          ['negative_count', 'سالب', 'int'],
        ],
        d.categories,
        obj(d.totals),
        'category_name_ar',
      ),
    ],
  },
  {
    key: 'wastage',
    title: 'التالف والهدر',
    description: 'قيمة الخسارة حسب السبب وحسب المنتج.',
    group: 'stock',
    usesPeriod: true,
    permission: 'stock',
    kpis: (d) => {
      const t = obj(d.totals);
      return [
        { label: 'قيمة الخسارة', value: t.total_cost, type: 'money', tone: 'bad' },
        { label: 'من تكلفة المبيعات', value: t.percent_of_cost_of_sales, type: 'percent' },
      ];
    },
    sections: (d) => {
      const total = { total_cost: obj(d.totals).total_cost };
      return [
        section(
          'حسب السبب',
          [
            ['reason_ar', 'السبب', 'text'],
            ['records_count', 'السجلات', 'int'],
            ['total_cost', 'قيمة الخسارة', 'money'],
          ],
          d.by_reason,
          total,
          'reason_ar',
        ),
        section(
          'حسب المنتج',
          [
            ['product_name_ar', 'المنتج', 'text'],
            ['unit_code', 'الوحدة', 'text'],
            ['records_count', 'السجلات', 'int'],
            ['quantity', 'الكمية', 'qty'],
            ['total_cost', 'قيمة الخسارة', 'money'],
          ],
          d.by_product,
          total,
          'product_name_ar',
        ),
      ];
    },
  },
  {
    key: 'price-changes',
    title: 'تغيّر الأسعار',
    description: 'كل تعديل على أسعار البيع أو الشراء ومن عدّله.',
    group: 'stock',
    usesPeriod: true,
    permission: 'stock',
    kpis: (d) => {
      const t = obj(d.totals);
      return [
        { label: 'التغييرات', value: t.changes_count, type: 'int' },
        { label: 'رفع', value: t.increases, type: 'int' },
        { label: 'تخفيض', value: t.decreases, type: 'int' },
      ];
    },
    sections: (d) => [
      section(
        'تغييرات الأسعار',
        [
          ['effective_from', 'التاريخ', 'datetime'],
          ['product_name_ar', 'المنتج', 'text'],
          ['unit_code', 'الوحدة', 'text'],
          ['old_price', 'السعر القديم', 'money'],
          ['new_price', 'السعر الجديد', 'money'],
          ['change', 'التغيير', 'money'],
          ['change_percent', 'التغيير %', 'percent'],
          ['reason', 'السبب', 'text'],
          ['changed_by', 'بواسطة', 'text'],
        ],
        d.rows,
      ),
    ],
  },
];

export const GROUPS: { key: ReportDef['group']; title: string }[] = [
  { key: 'sales', title: 'المبيعات' },
  { key: 'money', title: 'المال والديون' },
  { key: 'stock', title: 'المخزون' },
];

export function reportByKey(key: string | undefined): ReportDef | undefined {
  return REPORTS.find((r) => r.key === key);
}

export function canSee(def: ReportDef, permissions: string[]): boolean {
  if (permissions.includes('reports.financial')) return true;
  return def.permission === 'stock' && permissions.includes('reports.stock');
}
