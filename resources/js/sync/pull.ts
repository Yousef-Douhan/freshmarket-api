import type { Table } from 'dexie';
import type { ApiClient } from '../lib/api';
import { db } from '../db/db';

interface PullPage {
  changes?: Record<string, Record<string, unknown>[]>;
  cursor: string;
  has_more?: boolean;
  device?: { code?: string; sequences?: { doc_type: string; period: string; last_number: number }[] };
}

/** الجداول التي يخزنها المتصفح، وأيها يُحذف بشاهد deleted_at. الجداول الأخرى في الرد تُتجاهل الآن. */
const TABLES: { name: string; table: () => Table; soft: boolean }[] = [
  { name: 'units', table: () => db.units, soft: false },
  { name: 'categories', table: () => db.categories, soft: true },
  { name: 'products', table: () => db.products, soft: true },
  { name: 'product_units', table: () => db.product_units, soft: false },
  { name: 'stock_levels', table: () => db.stock_levels, soft: false },
  { name: 'customers', table: () => db.customers, soft: true },
  { name: 'payment_methods', table: () => db.payment_methods, soft: false },
  { name: 'expense_categories', table: () => db.expense_categories, soft: false },
];

/** يطبّق صفحة واحدة في معاملة واحدة: صف عليه deleted_at يُحذف، وغيره يُدرج أو يُحدَّث. */
export async function applyChanges(changes: Record<string, Record<string, unknown>[]>): Promise<number> {
  let count = 0;
  await db.transaction('rw', TABLES.map((t) => t.table()), async () => {
    for (const { name, table, soft } of TABLES) {
      const rows = changes[name];
      if (!rows?.length) continue;
      const deleted = soft ? rows.filter((r) => r.deleted_at != null).map((r) => r.id as number) : [];
      const upserts = soft ? rows.filter((r) => r.deleted_at == null) : rows;
      if (upserts.length) await table().bulkPut(upserts);
      if (deleted.length) await table().bulkDelete(deleted);
      count += rows.length;
    }
  });
  return count;
}

/** آخر أرقام المستندات لهذا الجهاز من الخادم، حتى لا يتكرر رقم فاتورة بعد مسح المتصفح. */
export async function applySequences(sequences: { doc_type: string; period: string; last_number: number }[]): Promise<void> {
  for (const s of sequences) {
    const key = `seq:${s.doc_type}:${s.period}`;
    const local = Number((await db.getValue(key)) ?? 0);
    if (s.last_number > local) await db.setValue(key, String(s.last_number));
  }
}

/**
 * يسحب كل الصفحات حتى has_more = false. المؤشر لا يُحفظ إلا بعد تطبيق الصفحة محلياً،
 * فانقطاع الاتصال في المنتصف لا يضيّع شيئاً.
 */
export async function pull(api: ApiClient): Promise<void> {
  let cursor = await db.getValue('pull_cursor');

  for (;;) {
    const page = await api.get<PullPage>('/sync/pull', cursor ? { cursor } : undefined);
    await applyChanges(page.changes ?? {});
    if (page.device?.sequences) await applySequences(page.device.sequences);

    cursor = page.cursor;
    await db.setValue('pull_cursor', cursor);
    if (!page.has_more) break;
  }
}
