export interface Supplier {
  id: number;
  name: string;
  phone: string | null;
  whatsapp: string | null;
  contact_person: string | null;
  address: string | null;
  notes: string | null;
  /** موجب = مستحق للمورد علينا. */
  balance: string;
  total_purchases: string;
  total_paid: string;
  last_activity_at: string | null;
  is_active: boolean;
}

export interface PurchaseItem {
  id: number;
  product_id: number;
  product_unit_id: number;
  unit_code: string;
  quantity: string;
  base_quantity: string;
  unit_cost: string;
  discount_amount: string;
  line_total: string;
  landed_unit_cost: string;
  expiry_date: string | null;
}

export interface Purchase {
  id: number;
  purchase_no: string;
  supplier_invoice_no: string | null;
  supplier?: { id: number; name: string };
  purchased_at: string;
  status: 'received' | 'voided';
  payment_status: 'paid' | 'partial' | 'unpaid';
  subtotal: string;
  discount_amount: string;
  extra_costs: string;
  total: string;
  paid_amount: string;
  balance_due: string;
  notes: string | null;
  void_reason: string | null;
  items?: PurchaseItem[];
}

export function purchaseStatus(p: Pick<Purchase, 'status' | 'payment_status'>): { label: string; tone: 'ok' | 'warn' | 'danger' | 'muted' } {
  if (p.status === 'voided') return { label: 'ملغاة', tone: 'muted' };
  if (p.payment_status === 'paid') return { label: 'مدفوعة', tone: 'ok' };
  if (p.payment_status === 'partial') return { label: 'مدفوعة جزئياً', tone: 'warn' };
  return { label: 'غير مدفوعة', tone: 'danger' };
}
