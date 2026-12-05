import { useEffect, useMemo, useState } from 'react';
import { Link, useNavigate } from 'react-router';
import { useLiveQuery } from 'dexie-react-hooks';
import { useSession } from '../auth/AuthContext';
import { Icon } from '../components/Icon';
import { db, type Product, type ProductUnit, type Unit } from '../db/db';
import { ApiError } from '../lib/api';
import { illustrationUrl, tintFor } from '../lib/illustrations';
import { formatMoney, round, toApi, tryParse, ZERO, type Dec } from '../lib/money';
import { uuid } from '../lib/uuid';
import { unitShort } from '../pos/catalog';
import { SupplierFormDialog } from '../purchases/SupplierDialogs';
import type { Supplier } from '../purchases/types';
import { useSync } from '../sync/SyncContext';

interface Line {
  key: string;
  product: Product;
  units: { pu: ProductUnit; unit: Unit }[];
  productUnitId: number;
  qty: string;
  cost: string;
}

const lineTotal = (l: Line): Dec | null => {
  const q = tryParse(l.qty);
  const c = tryParse(l.cost);
  return q && c ? round(q.mul(c)) : null;
};

/**
 * فاتورة شراء الصباح (حالة الاستخدام UC-01): المورد، والأصناف بالكمية والتكلفة، والخصم،
 * وتكاليف النقل التي تتوزع على تكلفة الأصناف، والمدفوع الآن والباقي ديناً للمورد.
 */
export function PurchaseFormPage() {
  const { api } = useSession();
  const sync = useSync();
  const navigate = useNavigate();
  const [suppliers, setSuppliers] = useState<Supplier[]>([]);
  const [supplierId, setSupplierId] = useState<number | ''>('');
  const [invoiceNo, setInvoiceNo] = useState('');
  const [lines, setLines] = useState<Line[]>([]);
  const [search, setSearch] = useState('');
  const [discount, setDiscount] = useState('');
  const [extra, setExtra] = useState('');
  const [paidText, setPaidText] = useState('');
  const [methodId, setMethodId] = useState<number | null>(null);
  const [updatePrices, setUpdatePrices] = useState(true);
  const [notes, setNotes] = useState('');
  const [addingSupplier, setAddingSupplier] = useState(false);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<ApiError | null>(null);

  const methods = useLiveQuery(async () => (await db.payment_methods.toArray()).filter((m) => m.is_active).sort((a, b) => a.sort_order - b.sort_order), [], []);
  const products = useLiveQuery(async () => (await db.products.toArray()).filter((p) => p.is_active && !p.deleted_at).sort((a, b) => a.name_ar.localeCompare(b.name_ar, 'ar')), [], []);
  const method = methods.find((m) => m.id === methodId) ?? methods.find((m) => m.code === 'cash') ?? methods[0];

  useEffect(() => {
    api
      .get<{ data: Supplier[] }>('/suppliers', { per_page: 200 })
      .then((r) => setSuppliers(r.data.filter((s) => s.is_active)))
      .catch((e) => setError(e instanceof ApiError ? e : new ApiError('تعذر تحميل الموردين.')));
  }, [api]);

  async function addProduct(product: Product) {
    setSearch('');
    const [pus, units] = await Promise.all([db.product_units.where('product_id').equals(product.id).toArray(), db.units.toArray()]);
    const byId = new Map(units.map((u) => [u.id, u]));
    const opts = pus.filter((pu) => pu.is_active && byId.has(pu.unit_id)).map((pu) => ({ pu, unit: byId.get(pu.unit_id)! }));
    if (opts.length === 0) return;
    const def = opts.find((o) => o.pu.is_default_purchase) ?? opts[0];
    setLines((l) => [...l, { key: uuid(), product, units: opts, productUnitId: def.pu.id, qty: '', cost: def.pu.purchase_price ?? '' }]);
  }

  function update(key: string, patch: Partial<Line>) {
    setLines((l) =>
      l.map((x) => {
        if (x.key !== key) return x;
        const next = { ...x, ...patch };
        // تغيير الوحدة يملأ آخر سعر شراء لها
        if (patch.productUnitId !== undefined) next.cost = x.units.find((o) => o.pu.id === patch.productUnitId)?.pu.purchase_price ?? '';
        return next;
      }),
    );
  }

  const subtotal = lines.reduce((s, l) => s.add(lineTotal(l) ?? ZERO), ZERO);
  const disc = tryParse(discount) ?? ZERO;
  const ext = tryParse(extra) ?? ZERO;
  const total = subtotal.sub(disc).add(ext);
  const paid = paidText.trim() === '' ? ZERO : tryParse(paidText);
  const due = paid ? total.sub(paid) : null;
  const linesOk = lines.length > 0 && lines.every((l) => {
    const q = tryParse(l.qty);
    const c = tryParse(l.cost);
    return q && q.gt(ZERO) && q.decimalPlaces() <= 3 && c && !c.isNegative() && c.decimalPlaces() <= 2;
  });
  const valid = supplierId !== '' && linesOk && paid !== null && !paid.isNegative() && (due === null || !due.isNegative()) && !total.isNegative();

  const q = search.trim();
  const matches = useMemo(() => (q ? products.filter((p) => p.name_ar.includes(q) || (p.sku ?? '').toLowerCase().includes(q.toLowerCase())).slice(0, 8) : []), [products, q]);

  async function save() {
    setBusy(true);
    setError(null);
    try {
      const res = await api.post<{ data: { id: number } }>('/purchases', {
        uuid: uuid(),
        supplier_id: supplierId,
        supplier_invoice_no: invoiceNo.trim() || null,
        discount_amount: disc.gt(ZERO) ? toApi(disc) : null,
        extra_costs: ext.gt(ZERO) ? toApi(ext) : null,
        update_purchase_prices: updatePrices,
        notes: notes.trim() || null,
        items: lines.map((l) => ({ product_unit_id: l.productUnitId, quantity: toApi(tryParse(l.qty)!, 3), unit_cost: toApi(tryParse(l.cost)!) })),
        payments: paid && paid.gt(ZERO) && method ? [{ uuid: uuid(), payment_method_id: method.id, amount: toApi(paid) }] : [],
      });
      void sync.syncNow(); // الكميات الجديدة تصل لنقطة البيع
      navigate(`/purchases/${res.data.id}`, { replace: true });
    } catch (e) {
      setError(e instanceof ApiError ? e : new ApiError('تعذر حفظ فاتورة الشراء.'));
    } finally {
      setBusy(false);
    }
  }

  return (
    <>
      <Link to="/purchases" className="back-link">
        <Icon name="arrowLeft" size={18} />
        المشتريات
      </Link>
      <div className="page-head">
        <div>
          <h1>فاتورة شراء</h1>
          <p>البضاعة تدخل المخزون فور الحفظ، وتُحدَّث متوسطات التكلفة.</p>
        </div>
      </div>

      {error && (
        <div className="alert alert-danger" role="alert" style={{ marginBottom: 14 }}>
          <Icon name="alert" size={20} />
          {error.isOffline ? 'حفظ المشتريات يحتاج اتصالاً بالخادم.' : error.message}
        </div>
      )}

      <div className="purchase-grid">
        <div className="form-stack">
          <section className="card panel form-stack">
            <div className="two-cols">
              <div className="field">
                <label htmlFor="pf-supplier">المورد</label>
                <div className="with-btn">
                  <select id="pf-supplier" className="input select" value={supplierId} onChange={(e) => setSupplierId(e.target.value ? Number(e.target.value) : '')}>
                    <option value="">اختر المورد…</option>
                    {suppliers.map((s) => (
                      <option key={s.id} value={s.id}>
                        {s.name}
                      </option>
                    ))}
                  </select>
                  <button type="button" className="icon-btn" onClick={() => setAddingSupplier(true)} aria-label="مورد جديد" title="مورد جديد">
                    <Icon name="plus" size={18} />
                  </button>
                </div>
                {error?.field('supplier_id') && <span className="field-error">{error.field('supplier_id')}</span>}
              </div>
              <div className="field">
                <label htmlFor="pf-inv">رقم فاتورة المورد (اختياري)</label>
                <input id="pf-inv" className="input plain num" dir="ltr" value={invoiceNo} onChange={(e) => setInvoiceNo(e.target.value)} />
              </div>
            </div>
          </section>

          <section className="card panel form-stack">
            <div className="input-wrap product-search">
              <span className="input-icon">
                <Icon name="search" size={20} />
              </span>
              <input
                className="input"
                placeholder="أضف صنفاً: اكتب اسم المنتج"
                value={search}
                onChange={(e) => setSearch(e.target.value)}
                onKeyDown={(e) => {
                  if (e.key === 'Enter' && matches[0]) void addProduct(matches[0]);
                }}
                aria-label="إضافة منتج"
              />
              {matches.length > 0 && (
                <div className="suggest" role="listbox">
                  {matches.map((p) => (
                    <button key={p.id} type="button" role="option" aria-selected={false} onClick={() => void addProduct(p)}>
                      <span className="thumb" style={{ background: tintFor(p.name_ar) }}>
                        <img src={illustrationUrl(p.name_ar)} alt="" />
                      </span>
                      {p.name_ar}
                    </button>
                  ))}
                </div>
              )}
            </div>

            {lines.length === 0 ? (
              <p className="muted center-pad" style={{ margin: 0 }}>
                لا أصناف بعد.
              </p>
            ) : (
              <div className="p-lines">
                {lines.map((l, i) => {
                  const t = lineTotal(l);
                  return (
                    <div className="p-line" key={l.key}>
                      <span className="thumb" style={{ background: tintFor(l.product.name_ar) }}>
                        <img src={illustrationUrl(l.product.name_ar)} alt="" />
                      </span>
                      <strong className="p-name">{l.product.name_ar}</strong>
                      <select className="input select" value={l.productUnitId} onChange={(e) => update(l.key, { productUnitId: Number(e.target.value) })} aria-label="الوحدة">
                        {l.units.map((o) => (
                          <option key={o.pu.id} value={o.pu.id}>
                            {unitShort(o.unit)}
                          </option>
                        ))}
                      </select>
                      <label className="mini-field">
                        <span>الكمية</span>
                        <input className="input plain num" dir="ltr" inputMode="decimal" value={l.qty} onChange={(e) => update(l.key, { qty: e.target.value })} aria-invalid={!!error?.field(`items.${i}.quantity`)} />
                      </label>
                      <label className="mini-field">
                        <span>التكلفة ₪</span>
                        <input className="input plain num" dir="ltr" inputMode="decimal" value={l.cost} onChange={(e) => update(l.key, { cost: e.target.value })} aria-invalid={!!error?.field(`items.${i}.unit_cost`)} />
                      </label>
                      <strong className="num p-total">{t ? formatMoney(t) : '—'}</strong>
                      <button type="button" className="line-remove" onClick={() => setLines((x) => x.filter((y) => y.key !== l.key))} aria-label={`حذف ${l.product.name_ar}`}>
                        <Icon name="close" size={18} />
                      </button>
                    </div>
                  );
                })}
              </div>
            )}
          </section>
        </div>

        <aside className="card panel form-stack purchase-side">
          <h2 className="section-title">المبالغ</h2>
          <div className="total-row">
            <span>المجموع</span>
            <strong className="num" style={{ fontSize: 18 }}>
              {formatMoney(subtotal)}
            </strong>
          </div>
          <div className="two-cols">
            <div className="field">
              <label htmlFor="pf-disc">خصم المورد</label>
              <input id="pf-disc" className="input plain num" dir="ltr" inputMode="decimal" value={discount} onChange={(e) => setDiscount(e.target.value)} placeholder="0" />
            </div>
            <div className="field">
              <label htmlFor="pf-extra">نقل وتحميل</label>
              <input id="pf-extra" className="input plain num" dir="ltr" inputMode="decimal" value={extra} onChange={(e) => setExtra(e.target.value)} placeholder="0" />
            </div>
          </div>
          {ext.gt(ZERO) && <small className="muted">تكلفة النقل تتوزع على الأصناف حسب قيمتها، فترتفع تكلفتها الفعلية.</small>}
          <div className="total-row">
            <span>الإجمالي</span>
            <strong className="num">{formatMoney(total)}</strong>
          </div>

          <div className="field">
            <label htmlFor="pf-paid">المدفوع الآن</label>
            <input id="pf-paid" className="input plain num" dir="ltr" inputMode="decimal" value={paidText} onChange={(e) => setPaidText(e.target.value)} placeholder="0 = كله دين" />
            <div className="quick-cash">
              <button type="button" onClick={() => setPaidText(toApi(total))}>
                كامل المبلغ
              </button>
              <button type="button" onClick={() => setPaidText('')}>
                دين كامل
              </button>
            </div>
          </div>
          {paid && paid.gt(ZERO) && methods.length > 1 && (
            <fieldset className="radio-cards inline">
              <legend>من أين؟</legend>
              {methods.map((m) => (
                <label key={m.id} className={method?.id === m.id ? 'on' : ''}>
                  <input type="radio" name="pf-method" checked={method?.id === m.id} onChange={() => setMethodId(m.id)} />
                  <strong>{m.name_ar}</strong>
                </label>
              ))}
            </fieldset>
          )}
          {due && due.gt(ZERO) && (
            <div className="summary-row warn">
              <span>يبقى ديناً للمورد</span>
              <strong className="num">{formatMoney(due)}</strong>
            </div>
          )}
          {due && due.isNegative() && <span className="field-error">المدفوع أكبر من الإجمالي.</span>}

          <label className="switch">
            <input type="checkbox" checked={updatePrices} onChange={(e) => setUpdatePrices(e.target.checked)} />
            <span>تحديث سعر الشراء الحالي للأصناف</span>
          </label>
          <div className="field">
            <label htmlFor="pf-notes">ملاحظات</label>
            <input id="pf-notes" className="input plain" value={notes} onChange={(e) => setNotes(e.target.value)} />
          </div>
          <button type="button" className="btn btn-accent btn-lg btn-block" disabled={busy || !valid} onClick={() => void save()}>
            {busy ? <span className="spinner" /> : <>حفظ فاتورة الشراء · <span className="num">{formatMoney(total)}</span></>}
          </button>
        </aside>
      </div>

      {addingSupplier && (
        <SupplierFormDialog
          onClose={() => setAddingSupplier(false)}
          onSaved={(s) => {
            setSuppliers((x) => [...x, s].sort((a, b) => a.name.localeCompare(b.name, 'ar')));
            setSupplierId(s.id);
            setAddingSupplier(false);
          }}
        />
      )}
    </>
  );
}

