/** فاتورة بيع كما يرسلها SaleResource. المبالغ نصوص عشرية. */
export interface SaleItem {
  id: number;
  product_id: number;
  product_unit_id: number;
  product_name_ar: string;
  unit_code: string;
  quantity: string;
  list_price: string;
  unit_price: string;
  price_overridden: boolean;
  override_reason: string | null;
  discount_amount: string;
  line_total: string;
  returned_quantity: string;
}

export type SaleStatus = 'completed' | 'voided';
export type PaymentStatus = 'paid' | 'partial' | 'unpaid';

export interface Sale {
  id: number;
  uuid: string;
  invoice_no: string;
  sold_at: string;
  status: SaleStatus;
  payment_status: PaymentStatus;
  customer: { id: number | null; name: string | null; phone: string | null; is_walk_in: boolean };
  cashier?: { id: number; name: string };
  subtotal: string;
  discount_amount: string;
  total: string;
  paid_amount: string;
  returned_amount: string;
  balance_due: string;
  notes: string | null;
  void_reason: string | null;
  review_required: boolean;
  created_offline: boolean;
  voided_at: string | null;
  items?: SaleItem[];
  returns?: { id: number; return_no: string; returned_at: string; total: string; refunded_amount: string }[];
  payments?: { receipt_no: string; paid_at: string; allocated: string }[];
}

export interface Paginated<T> {
  data: T[];
  meta: { current_page: number; last_page: number; total: number };
}

export const PAYMENT_LABEL: Record<PaymentStatus, string> = { paid: 'مدفوعة', partial: 'مدفوعة جزئياً', unpaid: 'غير مدفوعة' };

/** حالة الفاتورة للعرض: الملغاة تتقدم على حالة الدفع. */
export function statusOf(sale: Pick<Sale, 'status' | 'payment_status'>): { label: string; tone: 'ok' | 'warn' | 'danger' | 'muted' } {
  if (sale.status === 'voided') return { label: 'ملغاة', tone: 'muted' };
  if (sale.payment_status === 'paid') return { label: 'مدفوعة', tone: 'ok' };
  if (sale.payment_status === 'partial') return { label: 'مدفوعة جزئياً', tone: 'warn' };
  return { label: 'غير مدفوعة', tone: 'danger' };
}

export const UNIT_SHORT: Record<string, string> = { KG: 'كغم', G: 'غم', PC: 'حبة', BOX: 'صندوق', BUNDLE: 'ربطة' };
