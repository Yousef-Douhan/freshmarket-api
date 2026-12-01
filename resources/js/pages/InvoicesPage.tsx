import { useCallback, useEffect, useState } from 'react';
import { Link } from 'react-router';
import { useLiveQuery } from 'dexie-react-hooks';
import { useSession } from '../auth/AuthContext';
import { Icon } from '../components/Icon';
import { db, type OutboxOperation } from '../db/db';
import { statusOf, type Paginated, type Sale } from '../invoices/types';
import { ApiError } from '../lib/api';
import { dateTime } from '../lib/dates';
import { formatMoney, parse, ZERO } from '../lib/money';
import { useSync } from '../sync/SyncContext';

type Filter = 'all' | 'paid' | 'partial' | 'unpaid' | 'voided';
const FILTERS: [Filter, string][] = [
  ['all', 'الكل'],
  ['paid', 'مدفوعة'],
  ['partial', 'جزئية'],
  ['unpaid', 'غير مدفوعة'],
  ['voided', 'ملغاة'],
];

const todayIso = () => new Date().toLocaleDateString('en-CA'); // YYYY-MM-DD بالتوقيت المحلي

/**
 * الفواتير: من الخادم مع البحث والتصفية، وفوقها فواتير هذا الجهاز التي لم تُرفع بعد أو رفضها الخادم.
 * الكمبيوتر: جدول. الجوال: بطاقات.
 */
export function InvoicesPage() {
  const { api } = useSession();
  const sync = useSync();
  const [search, setSearch] = useState('');
  const [filter, setFilter] = useState<Filter>('all');
  const [from, setFrom] = useState(todayIso);
  const [to, setTo] = useState(todayIso);
  const [rows, setRows] = useState<Sale[]>([]);
  const [page, setPage] = useState(1);
  const [lastPage, setLastPage] = useState(1);
  const [total, setTotal] = useState(0);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<ApiError | null>(null);

  const local = useLiveQuery(
    async () => (await db.outbox.where('status').anyOf('pending', 'deferred', 'rejected', 'conflict').toArray()).filter((o) => o.entity === 'sale').reverse(),
    [],
    [] as OutboxOperation[],
  );

  const load = useCallback(
    async (pageNo: number) => {
      setLoading(true);
      setError(null);
      try {
        const body = await api.get<Paginated<Sale>>('/sales', {
          search: search.trim() || undefined,
          from: from || undefined,
          to: to || undefined,
          status: filter === 'voided' ? 'voided' : filter === 'all' ? undefined : 'completed',
          payment_status: filter === 'paid' || filter === 'partial' || filter === 'unpaid' ? filter : undefined,
          per_page: 30,
          page: pageNo,
        });
        setRows((current) => (pageNo === 1 ? body.data : [...current, ...body.data]));
        setPage(body.meta.current_page);
        setLastPage(body.meta.last_page);
        setTotal(body.meta.total);
      } catch (e) {
        setError(e instanceof ApiError ? e : new ApiError('تعذر تحميل الفواتير.'));
      } finally {
        setLoading(false);
      }
    },
    [api, search, from, to, filter],
  );

  // تحميل من جديد عند تغيير التصفية، وبعد كل مزامنة ناجحة (فاتورة رُفعت للتو)
  useEffect(() => {
    const t = setTimeout(() => void load(1), search ? 300 : 0);
    return () => clearTimeout(t);
  }, [load, search, sync.lastSyncAt]);

  const sum = rows.filter((r) => r.status !== 'voided').reduce((s, r) => s.add(parse(r.total)), ZERO);

  return (
    <>
      <div className="page-head">
        <div>
          <h1>الفواتير</h1>
          <p>
            {total} فاتورة · <span className="num">{formatMoney(sum)}</span>
          </p>
        </div>
      </div>

      <div className="card filters">
        <div className="input-wrap grow">
          <span className="input-icon">
            <Icon name="search" size={20} />
          </span>
          <input className="input" placeholder="رقم الفاتورة أو اسم العميل" value={search} onChange={(e) => setSearch(e.target.value)} aria-label="بحث" />
        </div>
        <label className="date-field">
          <span>من</span>
          <input type="date" className="input num" value={from} max={to || undefined} onChange={(e) => setFrom(e.target.value)} />
        </label>
        <label className="date-field">
          <span>إلى</span>
          <input type="date" className="input num" value={to} min={from || undefined} onChange={(e) => setTo(e.target.value)} />
        </label>
        <button
          type="button"
          className="btn btn-ghost"
          onClick={() => {
            setFrom('');
            setTo('');
          }}
        >
          كل الأيام
        </button>
      </div>

      <div className="chips-row" role="tablist" aria-label="حالة الفاتورة">
        {FILTERS.map(([key, label]) => (
          <button key={key} type="button" role="tab" aria-selected={filter === key} className={filter === key ? 'on' : ''} onClick={() => setFilter(key)}>
            {label}
          </button>
        ))}
      </div>

      {local.length > 0 && (
        <section className="card local-sales" aria-label="فواتير لم تُرفع">
          <div className="panel-head">
            <h2>على هذا الجهاز</h2>
            <button type="button" className="btn btn-ghost" onClick={() => void sync.syncNow()} disabled={sync.running}>
              <Icon name="refresh" size={18} />
              رفع الآن
            </button>
          </div>
          {local.map((op) => {
            const failed = op.status === 'rejected' || op.status === 'conflict';
            return (
              <div className="list-row" key={op.operation_uuid}>
                <span className={`lead ${failed ? 'bad' : 'wait'}`}>
                  <Icon name={failed ? 'alert' : 'cloudOff'} size={20} />
                </span>
                <div className="grow">
                  <div className="title num">{op.summary?.invoice_no ?? op.entity_uuid}</div>
                  <div className="sub">
                    {failed ? `رفضها الخادم: ${op.last_error ?? 'بلا سبب'}` : 'بانتظار الرفع للخادم'} · {dateTime(new Date(op.created_at))}
                    {op.summary?.customer ? ` · ${op.summary.customer}` : ''}
                  </div>
                </div>
                <strong className="num">{op.summary?.total ? formatMoney(op.summary.total) : ''}</strong>
              </div>
            );
          })}
        </section>
      )}

      {error && (
        <div className="alert alert-warning" role="alert" style={{ marginBottom: 12 }}>
          <Icon name={error.isOffline ? 'cloudOff' : 'alert'} size={20} />
          {error.isOffline ? 'دون اتصال: قائمة الفواتير تحتاج الخادم. فواتير هذا الجهاز تظهر أعلاه.' : error.message}
        </div>
      )}

      {!error && !loading && rows.length === 0 ? (
        <div className="card empty">
          <div className="art">
            <Icon name="receipt" size={30} />
          </div>
          <h2>لا فواتير</h2>
          <p style={{ margin: 0 }}>لا توجد فواتير بهذه التصفية.</p>
        </div>
      ) : (
        rows.length > 0 && (
          <div className="card table-card">
            <table className="table">
              <thead>
                <tr>
                  <th>رقم الفاتورة</th>
                  <th>الوقت</th>
                  <th>العميل</th>
                  <th>الكاشير</th>
                  <th className="end">الإجمالي</th>
                  <th className="end">المتبقي</th>
                  <th>الحالة</th>
                </tr>
              </thead>
              <tbody>
                {rows.map((s) => {
                  const st = statusOf(s);
                  return (
                    <tr key={s.id} className={s.status === 'voided' ? 'voided' : undefined}>
                      <td data-label="رقم الفاتورة">
                        <Link to={`/invoices/${s.id}`} className="num strong">
                          {s.invoice_no}
                        </Link>
                        {s.review_required && <span className="tag warn">مراجعة</span>}
                      </td>
                      <td data-label="الوقت" className="muted">
                        {dateTime(new Date(s.sold_at))}
                      </td>
                      <td data-label="العميل">{s.customer.name ?? <span className="muted">عميل نقدي</span>}</td>
                      <td data-label="الكاشير" className="muted">
                        {s.cashier?.name}
                      </td>
                      <td data-label="الإجمالي" className="end num strong">
                        {formatMoney(s.total)}
                      </td>
                      <td data-label="المتبقي" className={`end num ${parse(s.balance_due).gt(ZERO) ? 'debt' : 'muted'}`}>
                        {formatMoney(s.balance_due)}
                      </td>
                      <td data-label="الحالة">
                        <span className={`tag ${st.tone}`}>{st.label}</span>
                      </td>
                    </tr>
                  );
                })}
              </tbody>
            </table>
          </div>
        )
      )}

      {loading && <div className="center-pad"><span className="spinner" /></div>}
      {!loading && page < lastPage && (
        <div className="center-pad">
          <button type="button" className="btn btn-ghost" onClick={() => void load(page + 1)}>
            تحميل المزيد
          </button>
        </div>
      )}
    </>
  );
}
