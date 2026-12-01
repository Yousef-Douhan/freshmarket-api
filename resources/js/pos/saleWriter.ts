import { db, type Customer } from '../db/db';
import { parse, toApi, ZERO, type Dec } from '../lib/money';
import { uuid } from '../lib/uuid';
import { baseQuantity, cartTotal, unitPrice, type CartLine } from './cart';

export class SaleError extends Error {}

export interface SavedSale {
  uuid: string;
  invoiceNo: string;
  total: Dec;
  /** المسجل كدفعة (لا يتجاوز الإجمالي). */
  paid: Dec;
  /** الباقي للعميل من النقد المستلم. */
  change: Dec;
  /** المتبقي ديناً على العميل. */
  due: Dec;
}

/** رقم الفاتورة: {كود الجهاز}-{سنة وشهر}-{تسلسل من 6 خانات}، مثل A02-2612-000001 (مطابق لـ DocumentNumberService). */
export function invoiceNumber(deviceCode: string, at: Date, seq: number): string {
  const period = `${String(at.getFullYear() % 100).padStart(2, '0')}${String(at.getMonth() + 1).padStart(2, '0')}`;
  return `${deviceCode}-${period}-${String(seq).padStart(6, '0')}`;
}

/**
 * يحفظ فاتورة البيع في المتصفح دون انتظار الخادم (القسم 10.2)، في معاملة واحدة:
 * رقم الفاتورة من تسلسل الجهاز، والعملية في الصندوق الصادر، وإنقاص المخزون، وزيادة دين العميل.
 * الخادم يعيد حساب كل شيء عند الرفع، وقيمه هي المعتمدة في أول مزامنة بعدها.
 *
 * received = النقد المستلم. أكبر من الإجمالي ← باقٍ للعميل، وأقل ← الفرق دين على customer.
 */
export async function saveSale({
  lines,
  received,
  customer,
  deviceCode,
  now = new Date(),
}: {
  lines: CartLine[];
  received: Dec;
  customer: Customer | null;
  deviceCode: string;
  now?: Date;
}): Promise<SavedSale> {
  if (lines.length === 0) throw new SaleError('السلة فارغة.');
  if (received.isNegative()) throw new SaleError('المبلغ المستلم لا يمكن أن يكون سالباً.');

  const total = cartTotal(lines);
  const paid = received.gt(total) ? total : received;
  const change = received.sub(paid);
  const due = total.sub(paid);
  if (due.gt(ZERO) && !customer) {
    throw new SaleError('المبلغ المستلم أقل من الإجمالي. اختر عميلاً لتسجيل الباقي ديناً عليه.');
  }

  return db.transaction('rw', [db.kv, db.outbox, db.stock_levels, db.customers, db.payment_methods], async () => {
    const cash = paid.gt(ZERO) ? (await db.payment_methods.where('code').equals('cash').toArray()).find((m) => m.is_active) : undefined;
    if (paid.gt(ZERO) && !cash) throw new SaleError('طريقة الدفع النقدي غير موجودة. زامن البيانات أولاً.');

    const period = invoiceNumber(deviceCode, now, 0).split('-')[1];
    const seqKey = `seq:sale:${period}`;
    const seq = Number((await db.getValue(seqKey)) ?? 0) + 1;
    await db.setValue(seqKey, String(seq));
    const invoiceNo = invoiceNumber(deviceCode, now, seq);

    const saleUuid = uuid();
    const nowIso = now.toISOString();

    await db.outbox.add({
      operation_uuid: uuid(),
      entity: 'sale',
      action: 'create',
      entity_uuid: saleUuid,
      payload: {
        uuid: saleUuid,
        created_offline: true,
        invoice_no: invoiceNo,
        sold_at: nowIso,
        customer_id: customer?.id ?? null,
        items: lines.map((l) => ({
          uuid: l.id,
          product_unit_id: l.productUnit.id,
          quantity: toApi(l.quantity, 3),
          list_price: toApi(unitPrice(l)),
        })),
        payments: paid.gt(ZERO) ? [{ uuid: uuid(), payment_method_id: cash!.id, amount: toApi(paid) }] : [],
      },
      status: 'pending',
      attempts: 0,
      last_error: null,
      server_id: null,
      summary: { invoice_no: invoiceNo, total: toApi(total), customer: customer?.name ?? null },
      created_at: nowIso,
      updated_at: nowIso,
    });

    // المخزون المحلي بالوحدة الأساسية
    const byProduct = new Map<number, Dec>();
    for (const l of lines) byProduct.set(l.productId, (byProduct.get(l.productId) ?? ZERO).add(baseQuantity(l)));
    for (const [productId, qty] of byProduct) {
      const level = await db.stock_levels.where('product_id').equals(productId).first();
      if (level) await db.stock_levels.update(level.id, { quantity: toApi(parse(level.quantity).sub(qty), 3) });
    }

    // دين العميل المحلي
    if (customer && due.gt(ZERO)) {
      const current = await db.customers.get(customer.id);
      if (current) await db.customers.update(customer.id, { balance: toApi(parse(current.balance).add(due)) });
    }

    return { uuid: saleUuid, invoiceNo, total, paid, change, due };
  });
}
