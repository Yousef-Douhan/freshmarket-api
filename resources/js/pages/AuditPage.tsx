import { useCallback, useEffect, useState } from 'react';
import { Link, Navigate } from 'react-router';
import { useSession } from '../auth/AuthContext';
import { can } from '../auth/session';
import { Icon } from '../components/Icon';
import { ApiError } from '../lib/api';
import { dateTime } from '../lib/dates';
import type { ManagedUser } from '../users/types';

interface AuditEntry {
  id: number;
  action: string;
  label: string;
  category: string;
  subject_type: string | null;
  subject_id: number | null;
  reference: string | null;
  properties: Record<string, unknown> | null;
  user: { id: number; name: string } | null;
  device_code: string | null;
  ip: string | null;
  created_at: string;
}

interface AuditResponse {
  data: AuditEntry[];
  meta: { current_page: number; last_page: number; total: number; categories: Record<string, string> };
}

const todayIso = () => new Date().toLocaleDateString('en-CA');

/** رابط المستند المعني إن كان له صفحة في الموقع. */
function linkFor(e: AuditEntry): string | null {
  if (e.subject_id === null) return null;
  switch (e.subject_type) {
    case 'Sale':
      return `/invoices/${e.subject_id}`;
    case 'Customer':
      return `/customers/${e.subject_id}`;
    case 'Product':
      return `/products/${e.subject_id}`;
    case 'Purchase':
      return `/purchases/${e.subject_id}`;
    case 'Supplier':
      return `/suppliers/${e.subject_id}`;
    case 'StockCount':
      return `/stock/count/${e.subject_id}`;
    default:
      return null;
  }
}

const TONE: Record<string, string> = {
  sales: 'ok',
  money: 'warn',
  stock: 'muted',
  catalog: 'muted',
  users: 'danger',
  system: 'muted',
};

/** تفاصيل قصيرة من بيانات الطلب: سبب الإلغاء، أو عدد عمليات المزامنة، أو الحقول المعدّلة. */
function details(e: AuditEntry): string | null {
  const p = e.properties;
  if (!p) return null;
  if (e.action === 'sync.push' && typeof p.operations === 'number') return `${p.operations} عملية`;
  if (typeof p.reason === 'string' && p.reason) return `السبب: ${p.reason}`;
  if (p._truncated) return null;
  if (e.action === 'users.update' && typeof p.is_active === 'boolean') return p.is_active ? 'تفعيل الحساب' : 'إيقاف الحساب';
  if (e.action.endsWith('.update')) {
    const keys = Object.keys(p).filter((k) => k !== 'units');
    return keys.length ? `الحقول: ${keys.join('، ')}` : null;
  }
  return null;
}

/** سجل النشاط: من فعل ماذا ومتى ومن أي جهاز. للمدير فقط (audit.view). */
export function AuditPage() {
  const { api, session } = useSession();
  const allowed = can(session.user, 'audit.view');
  const [from, setFrom] = useState(todayIso);
  const [to, setTo] = useState(todayIso);
  const [userId, setUserId] = useState('');
  const [category, setCategory] = useState('');
  const [search, setSearch] = useState('');
  const [rows, setRows] = useState<AuditEntry[]>([]);
  const [categories, setCategories] = useState<Record<string, string>>({});
  const [users, setUsers] = useState<ManagedUser[]>([]);
  const [page, setPage] = useState(1);
  const [lastPage, setLastPage] = useState(1);
  const [total, setTotal] = useState(0);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<ApiError | null>(null);

  const load = useCallback(
    async (pageNo: number) => {
      setLoading(true);
      setError(null);
      try {
        const body = await api.get<AuditResponse>('/audit-logs', {
          from: from || undefined,
          to: to || undefined,
          user_id: userId || undefined,
          category: category || undefined,
          search: search.trim() || undefined,
          page: pageNo,
          per_page: 50,
        });
        setRows((current) => (pageNo === 1 ? body.data : [...current, ...body.data]));
        setCategories(body.meta.categories);
        setPage(body.meta.current_page);
        setLastPage(body.meta.last_page);
        setTotal(body.meta.total);
      } catch (e) {
        setError(e instanceof ApiError ? e : new ApiError('تعذر تحميل السجل.'));
      } finally {
        setLoading(false);
      }
    },
    [api, from, to, userId, category, search],
  );

  useEffect(() => {
    if (!allowed) return;
    const t = setTimeout(() => void load(1), search ? 300 : 0);
    return () => clearTimeout(t);
  }, [allowed, load, search]);

  // قائمة المستخدمين للتصفية (متاحة لمن يملك users.manage)
  useEffect(() => {
    if (!allowed || !can(session.user, 'users.manage')) return;
    api
      .get<{ data: ManagedUser[] }>('/users')
      .then((r) => setUsers(r.data))
      .catch(() => setUsers([]));
  }, [allowed, api, session.user]);

  if (!allowed) return <Navigate to="/more" replace />;

  return (
    <>
      <div className="page-head">
        <div>
          <h1>سجل النشاط</h1>
          <p>{total} عملية · من فعل ماذا ومتى</p>
        </div>
      </div>

      <div className="card filters">
        <div className="input-wrap grow">
          <span className="input-icon">
            <Icon name="search" size={20} />
          </span>
          <input className="input" placeholder="رقم الفاتورة أو اسم المنتج" value={search} onChange={(e) => setSearch(e.target.value)} aria-label="بحث" />
        </div>
        <label className="date-field">
          <span>من</span>
          <input type="date" className="input num" value={from} max={to || undefined} onChange={(e) => setFrom(e.target.value)} />
        </label>
        <label className="date-field">
          <span>إلى</span>
          <input type="date" className="input num" value={to} min={from || undefined} onChange={(e) => setTo(e.target.value)} />
        </label>
        {users.length > 0 && (
          <select className="input select" value={userId} onChange={(e) => setUserId(e.target.value)} aria-label="المستخدم" style={{ width: 'auto' }}>
            <option value="">كل المستخدمين</option>
            {users.map((u) => (
              <option key={u.id} value={u.id}>
                {u.name}
              </option>
            ))}
          </select>
        )}
      </div>

      <div className="chips-row" role="tablist" aria-label="نوع العملية">
        <button type="button" role="tab" aria-selected={category === ''} className={category === '' ? 'on' : ''} onClick={() => setCategory('')}>
          الكل
        </button>
        {Object.entries(categories).map(([key, label]) => (
          <button key={key} type="button" role="tab" aria-selected={category === key} className={category === key ? 'on' : ''} onClick={() => setCategory(key)}>
            {label}
          </button>
        ))}
      </div>

      {error && (
        <div className="alert alert-warning" role="alert" style={{ marginBottom: 12 }}>
          <Icon name={error.isOffline ? 'cloudOff' : 'alert'} size={20} />
          {error.isOffline ? 'سجل النشاط يحتاج اتصالاً بالخادم.' : error.message}
        </div>
      )}

      {!error && !loading && rows.length === 0 ? (
        <div className="card empty">
          <div className="art">
            <Icon name="shield" size={30} />
          </div>
          <h2>لا نشاط</h2>
          <p style={{ margin: 0 }}>لا عمليات مسجلة بهذه التصفية.</p>
        </div>
      ) : (
        rows.length > 0 && (
          <div className="card table-card">
            <table className="table">
              <thead>
                <tr>
                  <th>الوقت</th>
                  <th>العملية</th>
                  <th>المستند</th>
                  <th>المستخدم</th>
                  <th>الجهاز</th>
                </tr>
              </thead>
              <tbody>
                {rows.map((e) => {
                  const href = linkFor(e);
                  const extra = details(e);
                  return (
                    <tr key={e.id}>
                      <td data-label="الوقت" className="muted">
                        {dateTime(new Date(e.created_at))}
                      </td>
                      <td data-label="العملية">
                        <span className={`tag ${TONE[e.category] ?? 'muted'}`}>{e.label}</span>
                        {extra && <small className="muted audit-extra">{extra}</small>}
                      </td>
                      <td data-label="المستند">
                        {e.reference ? (
                          href ? (
                            <Link to={href} className="strong">
                              {e.reference}
                            </Link>
                          ) : (
                            e.reference
                          )
                        ) : (
                          <span className="muted">—</span>
                        )}
                      </td>
                      <td data-label="المستخدم">{e.user?.name ?? '—'}</td>
                      <td data-label="الجهاز" className="num muted">
                        {e.device_code ?? '—'}
                      </td>
                    </tr>
                  );
                })}
              </tbody>
            </table>
          </div>
        )
      )}

      {loading && (
        <div className="center-pad">
          <span className="spinner" />
        </div>
      )}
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
