export type StockStatus = 'ok' | 'low' | 'out' | 'negative';

export interface StockRow {
  product_id: number;
  name_ar: string;
  category_id: number | null;
  unit_code: string;
  quantity: string;
  min_stock_qty: string;
  avg_cost: string;
  stock_value: string;
  status: StockStatus;
}

export interface Movement {
  id: number;
  moved_at: string;
  movement_type: string;
  quantity: string;
  qty_after: string;
  unit_cost: string | null;
  reason: string | null;
}

export interface ExpiringBatch {
  batch_id: number;
  product_id: number;
  product_name_ar: string;
  remaining_qty: string;
  expiry_date: string;
  days_left: number;
}

export interface StockCount {
  id: number;
  count_no: string;
  status: 'in_progress' | 'approved' | 'cancelled' | string;
  scope: string;
  started_at: string;
  approved_at: string | null;
  difference_value: string | null;
  notes: string | null;
  items?: {
    product_id: number;
    product_name_ar: string | null;
    expected_qty: string;
    counted_qty: string | null;
    difference: string | null;
    difference_value: string | null;
  }[];
}

export const STATUS_LABEL: Record<StockStatus, { label: string; tone: 'ok' | 'warn' | 'danger' | 'muted' }> = {
  ok: { label: 'متوفر', tone: 'ok' },
  low: { label: 'منخفض', tone: 'warn' },
  out: { label: 'نفد', tone: 'danger' },
  negative: { label: 'سالب', tone: 'danger' },
};

export const MOVEMENT_LABEL: Record<string, string> = {
  opening: 'رصيد افتتاحي',
  purchase: 'شراء',
  purchase_return: 'مرتجع شراء',
  purchase_void: 'إلغاء شراء',
  sale: 'بيع',
  sale_return: 'مرتجع بيع',
  sale_void: 'إلغاء بيع',
  wastage: 'هدر',
  count_adjustment: 'تسوية جرد',
  manual_adjustment: 'تسوية يدوية',
};

export const WASTAGE_REASONS: [string, string][] = [
  ['spoiled', 'خربان / متعفن'],
  ['overripe', 'نضج زائد'],
  ['damaged', 'تالف أثناء النقل أو العرض'],
  ['expired', 'انتهت صلاحيته'],
  ['other', 'سبب آخر'],
];

export const ACTIVE_COUNT_KEY = 'fm.active_count';
