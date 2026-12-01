import { useCallback, useEffect, useState } from 'react';
import { Link, useNavigate } from 'react-router';
import { useSession } from '../auth/AuthContext';
import { can } from '../auth/session';
import { Icon } from '../components/Icon';
import { CustomerFormDialog } from '../customers/CustomerFormDialog';
import type { CustomerRow } from '../customers/types';
import { ApiError } from '../lib/api';
import { dateTime } from '../lib/dates';
import { formatMoney, parse, ZERO } from '../lib/money';

interface Page {
  data: CustomerRow[];
  meta: { current_page: number; last_page: number; total: number; total_debt?: string | string[] };
}

/** العملاء: البحث، وأصحاب الديون أولاً، وإضافة عميل. الكمبيوتر جدول، والجوال بطاقات. */
export function CustomersPage() {
  const { api, session } = useSession();
  const navigate = useNavigate();
  const [search, setSearch] = useState('');
  const [debtOnly, setDebtOnly] = useState(false);
  const [rows, setRows] = useState<CustomerRow[]>([]);
  const [page, setPage] = useState(1);
  const [lastPage, setLastPage] = useState(1);
  const [total, setTotal] = useState(0);
  const [totalDebt, setTotalDebt] = useState('0');
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<ApiError | null>(null);
  const [adding, setAdding] = useState(false);

  const load = useCallback(
    async (pageNo: number) => {
      setLoading(true);
      setError(null);
      try {
        const body = await api.get<Page>('/customers', { search: search.trim() || undefined, with_debt: debtOnly ? 1 : undefined, per_page: 50, page: pageNo });
        setRows((current) => (pageNo === 1 ? body.data : [...current, ...body.data]));
        setPage(body.meta.current_page);
        setLastPage(body.meta.last_page);
        setTotal(body.meta.total);
        const debt = body.meta.total_debt;
        setTotalDebt(String(Array.isArray(debt) ? debt[debt.length - 1] : (debt ?? '0')));
      } catch (e) {
        setError(e instanceof ApiError ? e : new ApiError('تعذر تحميل العملاء.'));
      } finally {
        setLoading(false);
      }
    },
    [api, search, debtOnly],
  );

  useEffect(() => {
    const t = setTimeout(() => void load(1), search ? 300 : 0);
    return () => clearTimeout(t);
  }, [load, search]);

  return (
    <>
      <div className="page-head">
        <div>
          <h1>العملاء</h1>
          <p>
            {total} عميل · ديون <span className="num debt">{formatMoney(totalDebt)}</span>
          </p>
        </div>
        {can(session.user, 'customers.create') && (
          <button type="button" className="btn btn-accent" onClick={() => setAdding(true)}>
            <Icon name="plus" size={18} />
            عميل جديد
          </button>
        )}
      </div>

      <div className="card filters">
        <div className="input-wrap grow">
          <span className="input-icon">
            <Icon name="search" size={20} />
          </span>
          <input className="input" placeholder="الاسم أو رقم الهاتف" value={search} onChange={(e) => setSearch(e.target.value)} aria-label="بحث" />
        </div>
        <label className="switch">
          <input type="checkbox" checked={debtOnly} onChange={(e) => setDebtOnly(e.target.checked)} />
          <span>عليهم دين فقط</span>
        </label>
      </div>

      {error && (
        <div className="alert alert-warning" role="alert" style={{ marginBottom: 12 }}>
          <Icon name={error.isOffline ? 'cloudOff' : 'alert'} size={20} />
          {error.isOffline ? 'قائمة العملاء الكاملة تحتاج الخادم. في شاشة البيع يمكنك اختيار العملاء المحفوظين على الجهاز.' : error.message}
        </div>
      )}

      {!error && !loading && rows.length === 0 ? (
        <div className="card empty">
          <div className="art">
            <Icon name="users" size={30} />
          </div>
          <h2>{search || debtOnly ? 'لا نتائج' : 'لا يوجد عملاء بعد'}</h2>
        </div>
      ) : (
        rows.length > 0 && (
          <div className="card table-card">
            <table className="table">
              <thead>
                <tr>
                  <th>العميل</th>
                  <th>الهاتف</th>
                  <th className="end">الرصيد</th>
                  <th className="end">سقف الدين</th>
                  <th>آخر حركة</th>
                </tr>
              </thead>
              <tbody>
                {rows.map((c) => {
                  const balance = parse(c.balance);
                  const over = c.credit_limit != null && balance.gt(parse(c.credit_limit));
                  return (
                    <tr key={c.id} className="clickable" onClick={() => navigate(`/customers/${c.id}`)}>
                      <td data-label="العميل">
                        <Link to={`/customers/${c.id}`} className="strong" onClick={(e) => e.stopPropagation()}>
                          {c.name}
                        </Link>
                        {!c.is_active && <span className="tag muted">موقوف</span>}
                        {over && <span className="tag danger">تجاوز السقف</span>}
                      </td>
                      <td data-label="الهاتف" className="num muted">
                        {c.phone ?? '—'}
                      </td>
                      <td data-label="الرصيد" className={`end num strong ${balance.gt(ZERO) ? 'debt' : balance.lt(ZERO) ? 'credit' : 'muted'}`}>
                        {balance.lt(ZERO) ? `له ${formatMoney(balance.abs())}` : formatMoney(balance)}
                      </td>
                      <td data-label="سقف الدين" className="end num muted">
                        {c.credit_limit ? formatMoney(c.credit_limit) : 'بلا سقف'}
                      </td>
                      <td data-label="آخر حركة" className="muted">
                        {c.last_activity_at ? dateTime(new Date(c.last_activity_at)) : '—'}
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

      {adding && (
        <CustomerFormDialog
          onClose={() => setAdding(false)}
          onSaved={(c) => {
            setAdding(false);
            navigate(`/customers/${c.id}`);
          }}
        />
      )}
    </>
  );
}
