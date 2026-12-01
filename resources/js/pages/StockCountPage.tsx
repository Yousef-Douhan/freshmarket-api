import { useCallback, useEffect, useState } from 'react';
import { Link, useNavigate, useParams } from 'react-router';
import { useSession } from '../auth/AuthContext';
import { can } from '../auth/session';
import { Icon } from '../components/Icon';
import { ApiError } from '../lib/api';
import { dateTime } from '../lib/dates';
import { illustrationUrl, tintFor } from '../lib/illustrations';
import { formatMoney, formatQty, parse, toApi, tryParse, ZERO } from '../lib/money';
import { ACTIVE_COUNT_KEY, type StockCount } from '../stock/types';
import { useSync } from '../sync/SyncContext';

/**
 * ورقة الجرد (القسم 7.10): لكل منتج الكمية المتوقعة وخانة للمعدود، والفرق يظهر فوراً.
 * الحفظ يسجّل ما عُدّ حتى الآن (يمكن المتابعة لاحقاً)، والاعتماد للمدير يسوّي الفروقات.
 */
export function StockCountPage() {
  const { id } = useParams();
  const { api, session } = useSession();
  const sync = useSync();
  const navigate = useNavigate();
  const [count, setCount] = useState<StockCount | null>(null);
  const [counted, setCounted] = useState<Record<number, string>>({});
  const [onlyLeft, setOnlyLeft] = useState(false);
  const [busy, setBusy] = useState<'save' | 'approve' | 'cancel' | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [saved, setSaved] = useState(false);

  const load = useCallback(async () => {
    try {
      const res = await api.get<{ data: StockCount }>(`/stock-counts/${id}`);
      setCount(res.data);
      const init: Record<number, string> = {};
      for (const i of res.data.items ?? []) if (i.counted_qty !== null) init[i.product_id] = formatQty(i.counted_qty);
      setCounted(init);
      if (res.data.status !== 'in_progress') forget();
    } catch (e) {
      setError(e instanceof ApiError ? (e.isOffline ? 'الجرد يحتاج اتصالاً بالخادم.' : e.message) : 'تعذر التحميل.');
    }
  }, [api, id]);

  useEffect(() => {
    void load();
  }, [load]);

  function forget() {
    try {
      localStorage.removeItem(ACTIVE_COUNT_KEY);
    } catch {
      // لا شيء
    }
  }

  async function save(): Promise<boolean> {
    if (!count) return false;
    setBusy('save');
    setError(null);
    try {
      const items = (count.items ?? []).map((i) => {
        const v = counted[i.product_id];
        const q = v !== undefined && v !== '' ? tryParse(v) : null;
        return { product_id: i.product_id, counted_qty: q ? toApi(q, 3) : null };
      });
      const res = await api.patch<{ data: StockCount }>(`/stock-counts/${count.id}/items`, { items });
      setCount((c) => (c ? { ...c, ...res.data, items: res.data.items ?? c.items } : c));
      setSaved(true);
      return true;
    } catch (e) {
      setError(e instanceof ApiError ? e.message : 'تعذر الحفظ.');
      return false;
    } finally {
      setBusy(null);
    }
  }

  async function approve() {
    if (!count || !(await save())) return;
    setBusy('approve');
    try {
      await api.post(`/stock-counts/${count.id}/approve`);
      forget();
      void sync.syncNow();
      await load();
    } catch (e) {
      setError(e instanceof ApiError ? e.message : 'تعذر الاعتماد.');
    } finally {
      setBusy(null);
    }
  }

  async function cancel() {
    if (!count || !window.confirm('إلغاء الجرد؟ لن تتغير أي كمية.')) return;
    setBusy('cancel');
    try {
      await api.post(`/stock-counts/${count.id}/cancel`);
      forget();
      navigate('/stock');
    } catch (e) {
      setError(e instanceof ApiError ? e.message : 'تعذر الإلغاء.');
    } finally {
      setBusy(null);
    }
  }

  if (!count) {
    return (
      <>
        <Link to="/stock" className="back-link">
          <Icon name="arrowLeft" size={18} />
          المخزون
        </Link>
        {error ? <div className="alert alert-warning">{error}</div> : <div className="skeleton" style={{ height: 320 }} />}
      </>
    );
  }

  const open = count.status === 'in_progress';
  const items = count.items ?? [];
  const done = items.filter((i) => (counted[i.product_id] ?? '') !== '').length;
  const shown = onlyLeft ? items.filter((i) => (counted[i.product_id] ?? '') === '') : items;

  return (
    <>
      <Link to="/stock" className="back-link">
        <Icon name="arrowLeft" size={18} />
        المخزون
      </Link>
      <div className="page-head">
        <div>
          <h1 className="num" dir="ltr" style={{ textAlign: 'right' }}>
            {count.count_no}
          </h1>
          <p>
            بدأ {dateTime(new Date(count.started_at))} · عُدّ {done} من {items.length}
            {!open && count.difference_value && (
              <>
                {' · '}فرق القيمة <span className="num">{formatMoney(count.difference_value)}</span>
              </>
            )}
          </p>
        </div>
        <div className="actions">
          <span className={`tag big ${open ? 'warn' : count.status === 'approved' ? 'ok' : 'muted'}`}>
            {open ? 'قيد الجرد' : count.status === 'approved' ? 'معتمد' : 'ملغى'}
          </span>
          {open && (
            <>
              <button type="button" className="btn btn-ghost danger" disabled={busy !== null} onClick={() => void cancel()}>
                إلغاء
              </button>
              <button type="button" className="btn btn-ghost" disabled={busy !== null} onClick={() => void save()}>
                {busy === 'save' ? <span className="spinner" /> : 'حفظ'}
              </button>
              {can(session.user, 'stock.approve_count') && (
                <button type="button" className="btn btn-accent" disabled={busy !== null || done === 0} onClick={() => void approve()}>
                  {busy === 'approve' ? <span className="spinner" /> : 'اعتماد وتسوية'}
                </button>
              )}
            </>
          )}
        </div>
      </div>

      <div className="progress" aria-label={`عُدّ ${done} من ${items.length}`}>
        <span style={{ width: `${items.length ? (done / items.length) * 100 : 0}%` }} />
      </div>

      {error && (
        <div className="alert alert-danger" role="alert" style={{ marginBottom: 12 }}>
          <Icon name="alert" size={20} />
          {error}
        </div>
      )}
      {saved && open && !error && (
        <div className="alert ok-alert" role="status" style={{ marginBottom: 12 }}>
          <Icon name="shield" size={20} />
          حُفظ ما عُدّ. يمكنك المتابعة لاحقاً من صفحة المخزون.
        </div>
      )}

      {open && (
        <label className="switch" style={{ marginBottom: 12 }}>
          <input type="checkbox" checked={onlyLeft} onChange={(e) => setOnlyLeft(e.target.checked)} />
          <span>اعرض غير المعدود فقط</span>
        </label>
      )}

      <div className="card table-card">
        <table className="table">
          <thead>
            <tr>
              <th>المنتج</th>
              <th className="end">المتوقع</th>
              <th>المعدود</th>
              <th className="end">الفرق</th>
            </tr>
          </thead>
          <tbody>
            {shown.map((i) => {
              const name = i.product_name_ar ?? `#${i.product_id}`;
              const text = counted[i.product_id] ?? '';
              const q = text !== '' ? tryParse(text) : null;
              const diff = !open && i.difference !== null ? parse(i.difference) : q ? q.sub(parse(i.expected_qty)) : null;
              return (
                <tr key={i.product_id}>
                  <td data-label="المنتج">
                    <span className="product-cell">
                      <span className="thumb" style={{ background: tintFor(name) }}>
                        <img src={illustrationUrl(name)} alt="" />
                      </span>
                      <strong>{name}</strong>
                    </span>
                  </td>
                  <td data-label="المتوقع" className="end num muted">
                    {formatQty(i.expected_qty)}
                  </td>
                  <td data-label="المعدود">
                    {open ? (
                      <input
                        className="input plain num count-input"
                        dir="ltr"
                        inputMode="decimal"
                        value={text}
                        onChange={(e) => {
                          setCounted((c) => ({ ...c, [i.product_id]: e.target.value }));
                          setSaved(false);
                        }}
                        aria-label={`المعدود من ${name}`}
                        aria-invalid={text !== '' && !q}
                      />
                    ) : (
                      <span className="num">{i.counted_qty !== null ? formatQty(i.counted_qty) : '—'}</span>
                    )}
                  </td>
                  <td data-label="الفرق" className={`end num strong ${diff ? (diff.gt(ZERO) ? 'credit' : diff.lt(ZERO) ? 'debt' : 'muted') : 'muted'}`}>
                    {diff ? (diff.isZero() ? 'مطابق' : `${diff.gt(ZERO) ? '+' : '−'}${formatQty(diff.abs())}`) : ''}
                  </td>
                </tr>
              );
            })}
          </tbody>
        </table>
      </div>
    </>
  );
}
