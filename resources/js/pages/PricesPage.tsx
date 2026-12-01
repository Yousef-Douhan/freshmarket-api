import { useCallback, useEffect, useMemo, useState } from 'react';
import { useSession } from '../auth/AuthContext';
import { Icon } from '../components/Icon';
import { Modal } from '../components/Modal';
import { UNIT_SHORT } from '../invoices/types';
import { ApiError } from '../lib/api';
import { dateTime } from '../lib/dates';
import { illustrationUrl, tintFor } from '../lib/illustrations';
import { formatMoney, parse, toApi, tryParse, westernDigits, ZERO } from '../lib/money';
import { useCategories } from '../pos/catalog';
import type { PriceHistoryRow, PriceRow } from '../products/types';
import { useSync } from '../sync/SyncContext';

type Method = 'percent' | 'amount';
type Step = '0.01' | '0.10' | '0.50' | '1';

/**
 * أسعار اليوم (القسم 6.3): جدول كل وحدات البيع بالسعر الحالي، والتعديل يدوياً أو دفعة واحدة
 * بنسبة أو مبلغ مع التقريب. الحفظ دفعة واحدة تُسجَّل في سجل الأسعار، وتصل لنقطة البيع بالمزامنة.
 */
export function PricesPage() {
  const { api } = useSession();
  const sync = useSync();
  const categories = useCategories();
  const [categoryId, setCategoryId] = useState<number | null>(null);
  const [rows, setRows] = useState<PriceRow[]>([]);
  const [edits, setEdits] = useState<Record<number, string>>({});
  const [search, setSearch] = useState('');
  const [method, setMethod] = useState<Method>('percent');
  const [value, setValue] = useState('');
  const [step, setStep] = useState<Step>('0.50');
  const [bulkMethod, setBulkMethod] = useState<'bulk_percent' | 'bulk_amount' | null>(null);
  const [reason, setReason] = useState('');
  const [loading, setLoading] = useState(true);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<ApiError | null>(null);
  const [savedCount, setSavedCount] = useState<number | null>(null);
  const [history, setHistory] = useState<PriceRow | null>(null);

  // الأسعار الحالية: معاينة بتغيير صفر تعيد كل الوحدات بأسعارها وهوامشها
  const load = useCallback(async () => {
    setLoading(true);
    setError(null);
    try {
      const body = await api.post<{ data: PriceRow[] }>('/prices/preview', {
        type: 'sale',
        method: 'amount',
        value: '0',
        category_id: categoryId ?? undefined,
      });
      setRows(body.data);
      setEdits({});
      setBulkMethod(null);
    } catch (e) {
      setError(e instanceof ApiError ? e : new ApiError('تعذر تحميل الأسعار.'));
    } finally {
      setLoading(false);
    }
  }, [api, categoryId]);

  useEffect(() => {
    void load();
  }, [load]);

  async function applyBulk() {
    const v = westernDigits(value).trim();
    if (!tryParse(v)) return;
    setBusy(true);
    setError(null);
    try {
      const body = await api.post<{ data: PriceRow[] }>('/prices/preview', {
        type: 'sale',
        method,
        value: v,
        round_step: step,
        category_id: categoryId ?? undefined,
      });
      const next: Record<number, string> = {};
      for (const r of body.data) if (r.changed && r.proposed_price) next[r.product_unit_id] = r.proposed_price;
      setEdits(next);
      setBulkMethod(method === 'percent' ? 'bulk_percent' : 'bulk_amount');
    } catch (e) {
      setError(e instanceof ApiError ? e : new ApiError('تعذر حساب الأسعار.'));
    } finally {
      setBusy(false);
    }
  }

  const changes = useMemo(
    () =>
      rows
        .map((r) => {
          const text = edits[r.product_unit_id];
          if (text === undefined) return null;
          const price = tryParse(text);
          const valid = price !== null && !price.isNegative() && price.decimalPlaces() <= 2;
          const changed = valid && !price.eq(parse(r.current_price));
          return { row: r, text, price, valid, changed };
        })
        .filter((x): x is NonNullable<typeof x> => x !== null),
    [rows, edits],
  );
  const toSave = changes.filter((c) => c.valid && c.changed);
  const invalid = changes.some((c) => !c.valid);

  async function save() {
    setBusy(true);
    setError(null);
    try {
      await api.post('/prices', {
        method: bulkMethod ?? (toSave.length === 1 ? 'single' : 'bulk_manual'),
        method_value: bulkMethod ? westernDigits(value).trim() : null,
        reason: reason.trim() || null,
        items: toSave.map((c) => ({ product_unit_id: c.row.product_unit_id, type: 'sale', price: toApi(c.price!) })),
      });
      setSavedCount(toSave.length);
      setReason('');
      void sync.syncNow(); // الأسعار الجديدة تصل لنقطة البيع فوراً
      await load();
    } catch (e) {
      setError(e instanceof ApiError ? e : new ApiError('تعذر حفظ الأسعار.'));
    } finally {
      setBusy(false);
    }
  }

  const q = search.trim();
  const shown = rows.filter((r) => !q || r.product_name_ar.includes(q));

  return (
    <>
      <div className="page-head">
        <div>
          <h1>أسعار اليوم</h1>
          <p>{rows.length} وحدة بيع · عدّل السعر مباشرة أو طبّق تغييراً على الكل</p>
        </div>
      </div>

      {savedCount !== null && (
        <div className="alert ok-alert" role="status" style={{ marginBottom: 14 }}>
          <Icon name="shield" size={20} />
          حُفظت {savedCount} أسعار، وتصل لنقطة البيع مع المزامنة.
          <button type="button" className="link-danger" style={{ color: 'inherit' }} onClick={() => setSavedCount(null)} aria-label="إغلاق">
            <Icon name="close" size={16} />
          </button>
        </div>
      )}

      <section className="card panel bulk" aria-label="تغيير جماعي">
        <div className="bulk-row">
          <div className="segmented small" role="radiogroup" aria-label="طريقة التغيير">
            <button type="button" role="radio" aria-checked={method === 'percent'} className={method === 'percent' ? 'on' : ''} onClick={() => setMethod('percent')}>
              نسبة %
            </button>
            <button type="button" role="radio" aria-checked={method === 'amount'} className={method === 'amount' ? 'on' : ''} onClick={() => setMethod('amount')}>
              مبلغ ₪
            </button>
          </div>
          <input
            className="input plain num"
            dir="ltr"
            inputMode="decimal"
            style={{ width: 120 }}
            placeholder={method === 'percent' ? '10 أو -5' : '0.50 أو -1'}
            value={value}
            onChange={(e) => setValue(e.target.value)}
            aria-label="قيمة التغيير"
          />
          <label className="inline-field">
            <span>التقريب لأقرب</span>
            <select className="input select" value={step} onChange={(e) => setStep(e.target.value as Step)}>
              <option value="0.01">0.01</option>
              <option value="0.10">0.10</option>
              <option value="0.50">نصف شيكل</option>
              <option value="1">شيكل</option>
            </select>
          </label>
          <button type="button" className="btn btn-primary" disabled={busy || !tryParse(westernDigits(value))} onClick={() => void applyBulk()}>
            احسب الأسعار الجديدة
          </button>
        </div>
        <p className="muted small" style={{ margin: '8px 0 0' }}>
          يُطبَّق على {categoryId ? 'الفئة المختارة' : 'كل المنتجات'}. لا يُحفظ شيء حتى تضغط «حفظ الأسعار»، ويمكنك تعديل أي سعر قبل الحفظ.
        </p>
      </section>

      <div className="filters-row">
        <div className="chips-row" role="tablist" aria-label="الفئات">
          <button type="button" role="tab" aria-selected={categoryId === null} className={categoryId === null ? 'on' : ''} onClick={() => setCategoryId(null)}>
            الكل
          </button>
          {categories.map((c) => (
            <button key={c.id} type="button" role="tab" aria-selected={categoryId === c.id} className={categoryId === c.id ? 'on' : ''} onClick={() => setCategoryId(c.id)}>
              {c.name_ar}
            </button>
          ))}
        </div>
        <div className="input-wrap" style={{ flex: '0 1 260px' }}>
          <span className="input-icon">
            <Icon name="search" size={18} />
          </span>
          <input className="input" style={{ height: 42 }} placeholder="بحث" value={search} onChange={(e) => setSearch(e.target.value)} aria-label="بحث عن منتج" />
        </div>
      </div>

      {error && (
        <div className="alert alert-danger" role="alert" style={{ marginBottom: 12 }}>
          <Icon name="alert" size={20} />
          {error.isOffline ? 'تغيير الأسعار يحتاج اتصالاً بالخادم.' : error.message}
        </div>
      )}

      <div className={`card table-card${loading ? ' dim' : ''}`}>
        <table className="table prices">
          <thead>
            <tr>
              <th>المنتج</th>
              <th className="end">سعر الشراء</th>
              <th className="end">السعر الحالي</th>
              <th>السعر الجديد</th>
              <th className="end">الهامش</th>
              <th />
            </tr>
          </thead>
          <tbody>
            {shown.map((r) => {
              const text = edits[r.product_unit_id];
              const price = text !== undefined ? tryParse(text) : null;
              const current = parse(r.current_price);
              const diff = price ? price.sub(current) : ZERO;
              const purchase = parse(r.purchase_price);
              const effective = price ?? current;
              const margin = effective.gt(ZERO) && purchase.gt(ZERO) ? effective.sub(purchase).div(effective).mul(100) : null;
              return (
                <tr key={r.product_unit_id} className={text !== undefined && !diff.isZero() ? 'edited' : undefined}>
                  <td data-label="المنتج">
                    <span className="product-cell">
                      <span className="thumb" style={{ background: tintFor(r.product_name_ar) }}>
                        <img src={illustrationUrl(r.product_name_ar)} alt="" />
                      </span>
                      <span>
                        <strong>{r.product_name_ar}</strong>
                        <small className="muted block">لكل {UNIT_SHORT[r.unit_code] ?? r.unit_code}</small>
                      </span>
                    </span>
                  </td>
                  <td data-label="سعر الشراء" className="end num muted">
                    {purchase.gt(ZERO) ? formatMoney(purchase) : '—'}
                  </td>
                  <td data-label="السعر الحالي" className="end num strong">
                    {r.current_price ? formatMoney(r.current_price) : '—'}
                  </td>
                  <td data-label="السعر الجديد">
                    <span className="price-edit">
                      <input
                        className="input plain num"
                        dir="ltr"
                        inputMode="decimal"
                        placeholder={r.current_price ?? '0.00'}
                        value={text ?? ''}
                        onChange={(e) => {
                          const v = e.target.value;
                          setEdits((x) => {
                            const next = { ...x };
                            if (v === '') delete next[r.product_unit_id];
                            else next[r.product_unit_id] = v;
                            return next;
                          });
                          setBulkMethod(null);
                        }}
                        aria-invalid={text !== undefined && !price}
                        aria-label={`السعر الجديد لـ ${r.product_name_ar}`}
                      />
                      {price && !diff.isZero() && (
                        <span className={`delta num ${diff.gt(ZERO) ? 'up' : 'down'}`}>
                          {diff.gt(ZERO) ? '▲' : '▼'} {formatMoney(diff.abs(), { currency: null })}
                        </span>
                      )}
                    </span>
                  </td>
                  <td data-label="الهامش" className={`end num ${margin && margin.lt(10) ? 'debt' : 'muted'}`}>
                    {margin ? `${margin.toFixed(1)}%` : '—'}
                  </td>
                  <td data-label="">
                    <button type="button" className="btn btn-ghost small-btn" onClick={() => setHistory(r)}>
                      السجل
                    </button>
                  </td>
                </tr>
              );
            })}
          </tbody>
        </table>
      </div>

      {(toSave.length > 0 || invalid) && (
        <div className="save-bar">
          <div className="grow">
            <strong>{toSave.length} أسعار تغيّرت</strong>
            {invalid && <small className="field-error block">بعض الأسعار غير صالحة (منزلتان عشريتان كحد أقصى).</small>}
          </div>
          <input className="input plain" style={{ flex: '1 1 200px', height: 44 }} placeholder="سبب التغيير (اختياري)" value={reason} onChange={(e) => setReason(e.target.value)} />
          <button type="button" className="btn btn-ghost" onClick={() => { setEdits({}); setBulkMethod(null); }}>
            تراجع
          </button>
          <button type="button" className="btn btn-accent" disabled={busy || invalid || toSave.length === 0} onClick={() => void save()}>
            {busy ? <span className="spinner" /> : 'حفظ الأسعار'}
          </button>
        </div>
      )}

      {history && <HistoryDialog row={history} onClose={() => setHistory(null)} />}
    </>
  );
}

function HistoryDialog({ row, onClose }: { row: PriceRow; onClose: () => void }) {
  const { api } = useSession();
  const [items, setItems] = useState<PriceHistoryRow[] | null>(null);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    api
      .get<{ data: PriceHistoryRow[] }>(`/product-units/${row.product_unit_id}/price-history`, { type: 'sale' })
      .then((b) => setItems(b.data))
      .catch((e) => setError(e instanceof ApiError ? e.message : 'تعذر التحميل.'));
  }, [api, row.product_unit_id]);

  return (
    <Modal title={`سجل أسعار ${row.product_name_ar}`} onClose={onClose} width={520}>
      {error && <p className="field-error">{error}</p>}
      {!items && !error && (
        <div className="center-pad">
          <span className="spinner" />
        </div>
      )}
      {items?.map((h) => (
        <div className="list-row" key={h.id}>
          <div className="grow">
            <div className="title num">
              {h.old_price ? `${formatMoney(h.old_price)} → ` : ''}
              {formatMoney(h.new_price)}
              {h.is_current && <span className="tag ok">الحالي</span>}
            </div>
            <div className="sub">
              {dateTime(new Date(h.effective_from))}
              {h.changed_by ? ` · ${h.changed_by.name}` : ''}
              {h.reason ? ` · ${h.reason}` : ''}
            </div>
          </div>
        </div>
      ))}
      {items?.length === 0 && <p className="muted">لا سجل بعد.</p>}
    </Modal>
  );
}
