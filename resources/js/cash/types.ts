export interface ShiftSummary {
  opening_amount: string;
  total_in: string;
  total_out: string;
  expected_amount: string;
  counted_amount: string | null;
  difference: string | null;
  by_type: { type: string; direction: 'in' | 'out'; movements: number; total: string }[];
}

export interface Shift {
  id: number;
  uuid: string;
  status: 'open' | 'closed';
  cash_account_name_ar?: string;
  opened_by?: string;
  opened_at: string;
  opening_amount: string;
  closed_at: string | null;
  expected_amount: string | null;
  counted_amount: string | null;
  difference: string | null;
  notes: string | null;
  summary?: ShiftSummary;
}

export interface Expense {
  id: number;
  uuid: string;
  category_name_ar?: string;
  amount: string;
  expense_date: string;
  description: string | null;
  payment_method_name_ar?: string;
  receipt_image_url: string | null;
  status: 'posted' | 'voided';
  void_reason: string | null;
  created_by?: string;
  created_at: string;
}

export interface CashAccount {
  id: number;
  name_ar: string;
  type: string;
  balance: string;
  is_active: boolean;
}

export const MOVEMENT_LABEL: Record<string, string> = {
  opening: 'تسوية عند الفتح (فرق عن رصيد الحساب)',
  sale_payment: 'مبيعات نقدية',
  customer_payment: 'دفعات العملاء',
  refund: 'مبالغ مردودة',
  supplier_payment: 'دفعات للموردين',
  expense: 'مصروفات',
  deposit: 'إيداع',
  withdrawal: 'سحب',
  owner_draw: 'سحب المالك',
  shift_difference: 'فرق الإغلاق (زيادة أو عجز)',
  reversal: 'عكس حركة',
};
