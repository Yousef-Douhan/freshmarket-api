import { useLiveQuery } from 'dexie-react-hooks';
import { db, type Category, type Customer, type Product, type ProductUnit, type StockLevel, type Unit } from '../db/db';
import { parse, ZERO } from '../lib/money';

/** منتج جاهز للعرض في نقطة البيع: وحدة البيع الافتراضية وسعرها والمخزون. */
export interface CatalogItem {
  product: Product;
  saleUnit: ProductUnit;
  unit: Unit;
  stock: StockLevel | null;
}

export interface UnitOption {
  productUnit: ProductUnit;
  unit: Unit;
}

export type StockState = 'available' | 'low' | 'out' | 'unknown';

/** الكتالوج من قاعدة المتصفح، ويتحدث تلقائياً بعد كل مزامنة أو بيع. */
export function useCatalog(): CatalogItem[] | undefined {
  return useLiveQuery(async () => {
    const [products, saleUnits, units, stock] = await Promise.all([
      db.products.toArray(),
      db.product_units.toArray(),
      db.units.toArray(),
      db.stock_levels.toArray(),
    ]);
    const unitById = new Map(units.map((u) => [u.id, u]));
    const saleUnitByProduct = new Map(saleUnits.filter((pu) => pu.is_default_sale && pu.is_active).map((pu) => [pu.product_id, pu]));
    const stockByProduct = new Map(stock.map((s) => [s.product_id, s]));

    const items: CatalogItem[] = [];
    for (const product of products) {
      if (!product.is_active || product.deleted_at) continue;
      const saleUnit = saleUnitByProduct.get(product.id);
      const unit = saleUnit && unitById.get(saleUnit.unit_id);
      if (!saleUnit || !unit) continue;
      items.push({ product, saleUnit, unit, stock: stockByProduct.get(product.id) ?? null });
    }
    return items.sort((a, b) => a.product.name_ar.localeCompare(b.product.name_ar, 'ar'));
  }, []);
}

export function useCategories(): Category[] {
  return (
    useLiveQuery(
      async () => (await db.categories.toArray()).filter((c) => c.is_active && !c.deleted_at).sort((a, b) => a.sort_order - b.sort_order),
      [],
    ) ?? []
  );
}

/** العملاء المسجلون النشطون (دون العميل النقدي). */
export function useCustomers(): Customer[] {
  return (
    useLiveQuery(
      async () => (await db.customers.toArray()).filter((c) => c.is_active && !c.is_walk_in && !c.deleted_at).sort((a, b) => a.name.localeCompare(b.name, 'ar')),
      [],
    ) ?? []
  );
}

/** وحدات البيع النشطة لمنتج (كغم، صندوق...)، الافتراضية أولاً. */
export async function unitsFor(productId: number): Promise<UnitOption[]> {
  const [pus, units] = await Promise.all([db.product_units.where('product_id').equals(productId).toArray(), db.units.toArray()]);
  const unitById = new Map(units.map((u) => [u.id, u]));
  return pus
    .filter((pu) => pu.is_active && unitById.has(pu.unit_id))
    .sort((a, b) => Number(b.is_default_sale) - Number(a.is_default_sale) || a.id - b.id)
    .map((pu) => ({ productUnit: pu, unit: unitById.get(pu.unit_id)! }));
}

export function stockStateOf(item: CatalogItem): StockState {
  if (!item.stock) return 'unknown';
  const qty = parse(item.stock.quantity);
  if (qty.lte(ZERO)) return 'out';
  const min = parse(item.product.min_stock_qty);
  return min.gt(ZERO) && qty.lte(min) ? 'low' : 'available';
}

/** اسم الوحدة المختصر بجانب السعر: "₪ / كغم". */
export function unitShort(unit: Unit): string {
  switch (unit.code) {
    case 'KG':
      return 'كغم';
    case 'G':
      return 'غم';
    case 'PC':
      return 'حبة';
    case 'BOX':
      return 'صندوق';
    case 'BUNDLE':
      return 'ربطة';
    default:
      return unit.name_ar;
  }
}
