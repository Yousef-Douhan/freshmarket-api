/** منتج كما يرسله ProductResource مع وحداته. المبالغ والكميات نصوص عشرية. */
export interface ProductUnitRow {
  id: number;
  unit_id: number;
  unit_code?: string;
  unit_name_ar?: string;
  conversion_factor: string;
  barcode: string | null;
  sale_price: string | null;
  purchase_price: string | null;
  price_updated_at: string | null;
  is_default_sale: boolean;
  is_default_purchase: boolean;
  is_active: boolean;
}

export interface ProductRow {
  id: number;
  name_ar: string;
  name_en: string | null;
  sku: string | null;
  image_url: string | null;
  category_id: number;
  category?: { id: number; name_ar: string } | null;
  base_unit_id: number;
  base_unit_code?: string;
  min_stock_qty: string;
  is_active: boolean;
  units?: ProductUnitRow[];
}

export interface UnitDef {
  id: number;
  code: string;
  name_ar: string;
  allows_fraction: boolean;
}

export interface CategoryDef {
  id: number;
  name_ar: string;
  is_active: boolean;
}

/** صف في جدول الأسعار (من /prices/preview). */
export interface PriceRow {
  product_unit_id: number;
  product_name_ar: string;
  unit_code: string;
  purchase_price: string;
  current_price: string | null;
  proposed_price: string | null;
  changed: boolean;
  margin_percent: string | null;
}

export interface PriceHistoryRow {
  id: number;
  price_type: 'sale' | 'purchase';
  old_price: string | null;
  new_price: string;
  effective_from: string;
  effective_to: string | null;
  is_current: boolean;
  changed_by?: { id: number; name: string };
  reason: string | null;
}
