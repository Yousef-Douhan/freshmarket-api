import { useCallback, useEffect, useState } from 'react';
import { useNavigate } from 'react-router';
import { useSession } from '../auth/AuthContext';
import { can } from '../auth/session';
import { Icon } from '../components/Icon';
import { Modal } from '../components/Modal';
import { UNIT_SHORT } from '../invoices/types';
import { ApiError } from '../lib/api';
import { illustrationUrl, tintFor } from '../lib/illustrations';
import { formatMoney, formatQty } from '../lib/money';
import { useCategories } from '../pos/catalog';
import { AdjustDialog, MovementsDialog, WastageDialog } from '../stock/StockDialogs';
import { ACTIVE_COUNT_KEY, STATUS_LABEL, type ExpiringBatch, type StockCount, type StockRow, type StockStatus } from '../stock/types';
import { useSync } from '../sync/SyncContext';

type Filter = 'all' | Exclude<StockStatus, 'ok'>;
const FILTERS: [Filter, string][] = [
  ['all', 'الكل'],
  ['low', 'منخفض'],
  ['out', 'نفد'],
  ['negative', 'سالب'],
];

/** المخزون: الكميات والحالة والقيمة، والهدر والتسوية والحركات، والجرد. */
export function StockPage() {
  const { api, session } = useSession();
  const sync = useSync();
  const navigate = useNavigate();
  const categories = useCategories();
  const user = session.user;
  const showCost = can(user, 'reports.financial');
  const [filter, setFilter] = useState<Filter>('all');
  const [categoryId, setCategoryId] = useState<number | null>(null);
  const [search, setSearch] = useState('');
  const [rows, setRows] = useState<StockRow[]>([]);
  const [totalValue, setTotalValue] = useState('0');
  const [expiring, setExpiring] = useState<ExpiringBatch[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<ApiError | null>(null);
  const [dialog, setDialog] = useState<{ kind: 'wastage' | 'adjust' | 'moves'; row: StockRow } | null>(null);
  const [startCount, setStartCount] = useState(false);
  const [notice, setNotice] = useState<string | null>(null);
  const activeCount = (() => {
    try {
      return localStorage.getItem(ACTIVE_COUNT_KEY);
    } catch {
      return null;
    }
  })();

  const load = useCallback(async () => {
    setLoading(true);
    setError(null);
    try {
      const [body, exp] = await Promise.all([
        api.get<{ data: StockRow[]; meta: { total_stock_value: string } }>('/stock', {
          search: search.trim() || undefined,
          category_id: categoryId ?? undefined,
          status: filter === 'all' ? undefined : filter,
          per_page: 500,
        }),
        api.get<{ data: ExpiringBatch[] }>('/stock/expiring', { days: 3 }).catch(() => ({ data: [] as ExpiringBatch[] })),
      ]);
      setRows(body.data);
      setTotalValue(body.meta.total_stock_value);
      setExpiring(exp.data);
    } catch (e) {
      setError(e instanceof ApiError ? e : new ApiError('تعذر تحميل المخزون.'));
    } finally {
      setLoading(false);
    }
  }, [api, search, categoryId, filter]);

  useEffect(() => {
    const t = setTimeout(() => void load(), search ? 300 : 0);
    return () => clearTimeout(t);
  }, [load, search]);

  function done(message?: string) {
    setDialog(null);
    if (message) setNotice(message);
    void load();
    void sync.syncNow(); // الكميات الجديدة تصل لنقطة البيع
  }

  const lowCount = rows.filter((r) => r.status !== 'ok').length;

  return (
    <>
      <div className="page-head">
        <div>
          <h1>المخزون</h1>
          <p>
            {rows.length} منتج{filter === 'all' && lowCount > 0 ? ` · ${lowCount} تحتاج انتباه` : ''}
            {showCost && (
              <>
                {' · '}القيمة <span className="num">{formatMoney(totalValue)}</span>
              </>
            )}
          </p>
        </div>
        <div className="actions">
          {can(user, 'stock.count') &&
            (activeCount ? (
              <button type="button" className="btn btn-accent" onClick={() => navigate(`/stock/count/${activeCount}`)}>
                <Icon name="grid" size={18} />
                متابعة الجرد
              </button>
            ) : (
              <button type="button" className="btn btn-ghost" onClick={() => setStartCount(true)}>
                <Icon name="grid" size={18} />
                جرد جديد
              </button>
            ))}
        </div>
      </div>

      {notice && (
        <div className="alert ok-alert" role="status" style={{ marginBottom: 12 }}>
          <Icon name="shield" size={20} />
          {notice}
        </div>
      )}

      {expiring.length > 0 && (
        <section className="card panel expiring" aria-label="قارب على الانتهاء">
          <div className="panel-head">
            <h2>تنتهي صلاحيتها خلال 3 أيام</h2>
          </div>
          <div className="exp-list">
            {expiring.map((b) => (
              <span key={b.batch_id} className={`exp-item${b.days_left <= 0 ? ' gone' : ''}`}>
                <strong>{b.product_name_ar}</strong>
                <span className="num">{formatQty(b.remaining_qty)}</span>
                <small>{b.days_left <= 0 ? 'انتهت' : b.days_left === 1 ? 'غداً' : `بعد ${b.days_left} أيام`}</small>
              </span>
            ))}
          </div>
        </section>
      )}

      <div className="card filters">
        <div className="input-wrap grow">
          <span className="input-icon">
            <Icon name="search" size={20} />
          </span>
          <input className="input" placeholder="اسم المنتج" value={search} onChange={(e) => setSearch(e.target.value)} aria-label="بحث" />
        </div>
        <div className="segmented small" role="radiogroup" aria-label="الحالة">
          {FILTERS.map(([key, label]) => (
            <button key={key} type="button" role="radio" aria-checked={filter === key} className={filter === key ? 'on' : ''} onClick={() => setFilter(key)}>
              {label}
            </button>
          ))}
        </div>
      </div>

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

      {error && (
        <div className="alert alert-warning" role="alert" style={{ marginBottom: 12 }}>
          <Icon name={error.isOffline ? 'cloudOff' : 'alert'} size={20} />
          {error.isOffline ? 'المخزون يحتاج اتصالاً بالخادم. الكميات في شاشة البيع من آخر مزامنة.' : error.message}
        </div>
      )}

      {loading && rows.length === 0 ? (
        <div className="skeleton" style={{ height: 320 }} />
      ) : rows.length === 0 && !error ? (
        <div className="card empty">
          <div className="art">
            <Icon name="box" size={30} />
          </div>
          <h2>{filter === 'all' ? 'لا منتجات' : 'لا منتجات بهذه الحالة'}</h2>
        </div>
      ) : (
        rows.length > 0 && (
          <div className={`card table-card${loading ? ' dim' : ''}`}>
            <table className="table">
              <thead>
                <tr>
                  <th>المنتج</th>
                  <th className="end">الكمية</th>
                  <th className="end">حد التنبيه</th>
                  <th>الحالة</th>
                  {showCost && <th className="end">متوسط التكلفة</th>}
                  {showCost && <th className="end">القيمة</th>}
                  <th />
                </tr>
              </thead>
              <tbody>
                {rows.map((r) => {
                  const st = STATUS_LABEL[r.status];
                  const unit = UNIT_SHORT[r.unit_code] ?? r.unit_code;
                  return (
                    <tr key={r.product_id}>
                      <td data-label="المنتج">
                        <span className="product-cell">
                          <span className="thumb" style={{ background: tintFor(r.name_ar) }}>
                            <img src={illustrationUrl(r.name_ar)} alt="" />
                          </span>
                          <strong>{r.name_ar}</strong>
                        </span>
                      </td>
                      <td data-label="الكمية" className={`end num strong ${r.status === 'ok' ? '' : 'debt'}`}>
                        {formatQty(r.quantity)} <small className="muted">{unit}</small>
                      </td>
                      <td data-label="حد التنبيه" className="end num muted">
                        {formatQty(r.min_stock_qty)}
                      </td>
                      <td data-label="الحالة">
                        <span className={`tag ${st.tone}`}>{st.label}</span>
                      </td>
                      {showCost && (
                        <td data-label="متوسط التكلفة" className="end num muted">
                          {formatMoney(r.avg_cost)}
                        </td>
                      )}
                      {showCost && (
                        <td data-label="القيمة" className="end num">
                          {formatMoney(r.stock_value)}
                        </td>
                      )}
                      <td data-label="">
                        <span className="row-actions">
                          <button type="button" className="btn btn-ghost small-btn" onClick={() => setDialog({ kind: 'moves', row: r })}>
                            الحركات
                          </button>
                          {can(user, 'stock.wastage') && (
                            <button type="button" className="btn btn-ghost small-btn danger" onClick={() => setDialog({ kind: 'wastage', row: r })}>
                              هدر
                            </button>
                          )}
                          {can(user, 'stock.adjust') && (
                            <button type="button" className="btn btn-ghost small-btn" onClick={() => setDialog({ kind: 'adjust', row: r })}>
                              تسوية
                            </button>
                          )}
                        </span>
                      </td>
                    </tr>
                  );
                })}
              </tbody>
            </table>
          </div>
        )
      )}

      {dialog?.kind === 'wastage' && <WastageDialog row={dialog.row} onClose={() => setDialog(null)} onDone={() => done('سُجّل الهدر.')} />}
      {dialog?.kind === 'adjust' && <AdjustDialog row={dialog.row} onClose={() => setDialog(null)} onDone={(m) => done(m)} />}
      {dialog?.kind === 'moves' && <MovementsDialog row={dialog.row} showCost={showCost} onClose={() => setDialog(null)} />}
      {startCount && <StartCountDialog onClose={() => setStartCount(false)} onStarted={(c) => navigate(`/stock/count/${c.id}`)} />}
    </>
  );
}

function StartCountDialog({ onClose, onStarted }: { onClose: () => void; onStarted: (c: StockCount) => void }) {
  const { api } = useSession();
  const categories = useCategories();
  const [scope, setScope] = useState<'full' | 'category'>('full');
  const [categoryId, setCategoryId] = useState<number | null>(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);

  async function submit() {
    setBusy(true);
    setError(null);
    try {
      const res = await api.post<{ data: StockCount }>('/stock-counts', { scope, category_id: scope === 'category' ? categoryId : null });
      try {
        localStorage.setItem(ACTIVE_COUNT_KEY, String(res.data.id));
      } catch {
        // لا شيء
      }
      onStarted(res.data);
    } catch (e) {
      setError(e instanceof ApiError ? (e.isOffline ? 'الجرد يحتاج اتصالاً بالخادم.' : e.message) : 'تعذر بدء الجرد.');
    } finally {
      setBusy(false);
    }
  }

  return (
    <Modal
      title="جرد جديد"
      onClose={onClose}
      footer={
        <button type="button" className="btn btn-primary btn-lg btn-block" disabled={busy || (scope === 'category' && !categoryId)} onClick={() => void submit()}>
          {busy ? <span className="spinner" /> : 'بدء الجرد'}
        </button>
      }
    >
      <div className="form-stack">
        <p className="muted" style={{ margin: 0 }}>
          يُسجّل النظام الكمية المتوقعة لحظة البدء، ثم تعدّ الموجود فعلاً. البيع يستمر أثناء الجرد، والفرق يُحسب لحظة الاعتماد.
        </p>
        <fieldset className="radio-cards">
          <legend>نطاق الجرد</legend>
          <label className={scope === 'full' ? 'on' : ''}>
            <input type="radio" name="scope" checked={scope === 'full'} onChange={() => setScope('full')} />
            <strong>كل المنتجات</strong>
            <small>جرد شامل للمحل.</small>
          </label>
          <label className={scope === 'category' ? 'on' : ''}>
            <input type="radio" name="scope" checked={scope === 'category'} onChange={() => setScope('category')} />
            <strong>فئة واحدة</strong>
            <small>مثلاً الخضروات فقط.</small>
          </label>
        </fieldset>
        {scope === 'category' && (
          <fieldset className="chip-picker">
            <legend>الفئة</legend>
            {categories.map((c) => (
              <button key={c.id} type="button" className={categoryId === c.id ? 'on' : ''} onClick={() => setCategoryId(c.id)}>
                {c.name_ar}
              </button>
            ))}
          </fieldset>
        )}
        {error && (
          <div className="alert alert-danger" role="alert">
            <Icon name="alert" size={18} />
            {error}
          </div>
        )}
      </div>
    </Modal>
  );
}
