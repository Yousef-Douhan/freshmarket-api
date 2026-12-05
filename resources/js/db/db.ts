import { Dexie, type EntityTable } from 'dexie';

/*
 * نسخة البيانات في المتصفح (IndexedDB عبر Dexie) — القسم 10.1.
 * الصفوف تُخزَّن كما يرسلها /sync/pull تماماً (أسماء الحقول snake_case، والمعرّف id هو معرّف الخادم).
 * المبالغ والكميات نصوص عشرية ("5.00") ولا تُخزَّن كأرقام أبداً.
 */

export interface Unit {
  id: number;
  code: string;
  name_ar: string;
  name_en: string | null;
  measure: string;
  allows_fraction: boolean;
  updated_at: string;
}

export interface Category {
  id: number;
  uuid: string;
  name_ar: string;
  kind: string;
  color: string | null;
  icon: string | null;
  sort_order: number;
  is_active: boolean;
  updated_at: string;
  deleted_at: string | null;
}

export interface Product {
  id: number;
  uuid: string;
  category_id: number | null;
  name_ar: string;
  name_en: string | null;
  sku: string | null;
  image_url: string | null;
  base_unit_id: number;
  min_stock_qty: string;
  is_active: boolean;
  updated_at: string;
  deleted_at: string | null;
}

export interface ProductUnit {
  id: number;
  uuid: string;
  product_id: number;
  unit_id: number;
  conversion_factor: string;
  barcode: string | null;
  sale_price: string;
  /** يصل فقط لمن يملك صلاحية رؤية التكلفة أو الشراء. */
  purchase_price?: string | null;
  is_default_sale: boolean;
  is_default_purchase?: boolean;
  is_active: boolean;
  updated_at: string;
}

export interface StockLevel {
  id: number;
  product_id: number;
  quantity: string;
  updated_at: string;
}

export interface Customer {
  id: number;
  uuid: string;
  name: string;
  phone: string | null;
  credit_limit: string | null;
  is_walk_in: boolean;
  balance: string;
  is_active: boolean;
  updated_at: string;
  deleted_at: string | null;
}

export interface PaymentMethod {
  id: number;
  code: string;
  name_ar: string;
  cash_account_id: number;
  is_active: boolean;
  sort_order: number;
}

export interface ExpenseCategory {
  id: number;
  name_ar: string;
  is_active: boolean;
  sort_order: number;
}

export type OutboxStatus = 'pending' | 'applied' | 'rejected' | 'conflict' | 'deferred';

/** الصندوق الصادر: كل عملية تُكتب هنا في نفس معاملة المستند، ولا تُعتبر مرفوعة إلا بعد تأكيد الخادم. */
export interface OutboxOperation {
  client_seq?: number;
  operation_uuid: string;
  entity: string;
  action: string;
  entity_uuid: string | null;
  payload: Record<string, unknown>;
  status: OutboxStatus;
  attempts: number;
  last_error: string | null;
  server_id: string | null;
  /** للعرض في الواجهة: رقم الفاتورة والإجمالي. */
  summary: { invoice_no?: string; total?: string; customer?: string | null } | null;
  created_at: string;
  updated_at: string;
}

/** قيم المزامنة: pull_cursor، last_pull_at، وآخر أرقام المستندات (seq:sale:2612). */
export interface KeyValue {
  key: string;
  value: string;
}

export class FreshMarketDB extends Dexie {
  units!: EntityTable<Unit, 'id'>;
  categories!: EntityTable<Category, 'id'>;
  products!: EntityTable<Product, 'id'>;
  product_units!: EntityTable<ProductUnit, 'id'>;
  stock_levels!: EntityTable<StockLevel, 'id'>;
  customers!: EntityTable<Customer, 'id'>;
  payment_methods!: EntityTable<PaymentMethod, 'id'>;
  expense_categories!: EntityTable<ExpenseCategory, 'id'>;
  outbox!: EntityTable<OutboxOperation, 'client_seq'>;
  kv!: EntityTable<KeyValue, 'key'>;

  constructor() {
    super('freshmarket');
    // القيم المنطقية لا تُفهرس في IndexedDB، فالتصفية بها تتم في الذاكرة (الجداول صغيرة).
    this.version(1).stores({
      units: 'id',
      categories: 'id',
      products: 'id, category_id',
      product_units: 'id, product_id',
      stock_levels: 'id, &product_id',
      customers: 'id, name, phone',
      payment_methods: 'id, code',
      expense_categories: 'id',
      outbox: '++client_seq, &operation_uuid, status',
      kv: 'key',
    });
  }

  async getValue(key: string): Promise<string | undefined> {
    return (await this.kv.get(key))?.value;
  }

  async setValue(key: string, value: string): Promise<void> {
    await this.kv.put({ key, value });
  }

  /** يمسح كل البيانات المحلية (عند تبديل المستخدم). */
  async clearAll(): Promise<void> {
    await this.transaction('rw', this.tables, async () => {
      await Promise.all(this.tables.map((t) => t.clear()));
    });
  }
}

export const db = new FreshMarketDB();
