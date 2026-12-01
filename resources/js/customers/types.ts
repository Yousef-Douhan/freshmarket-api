/** عميل كما يرسله CustomerResource. المبالغ نصوص عشرية. */
export interface CustomerRow {
  id: number;
  uuid: string;
  name: string;
  phone: string | null;
  address: string | null;
  notes: string | null;
  credit_limit: string | null;
  balance: string;
  total_purchases: string;
  total_paid: string;
  last_activity_at: string | null;
  is_active: boolean;
}

export interface LedgerEntry {
  id: number;
  entry_date: string;
  source_type: string;
  source_id: number | null;
  description: string | null;
  debit: string;
  credit: string;
  balance_after: string;
}

export interface Statement {
  customer: CustomerRow;
  from: string;
  to: string;
  opening_balance: string;
  total_debit: string;
  total_credit: string;
  closing_balance: string;
  entries: LedgerEntry[];
}

export const SOURCE_LABEL: Record<string, string> = {
  opening: 'رصيد افتتاحي',
  sale: 'فاتورة بيع',
  sale_void: 'إلغاء فاتورة',
  sale_return: 'مرتجع',
  payment: 'دفعة',
  payment_reversal: 'عكس دفعة',
  adjustment: 'تسوية',
};
