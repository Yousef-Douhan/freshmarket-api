import { useCallback, useEffect, useState } from 'react';
import { Link, useParams } from 'react-router';
import { useSession } from '../auth/AuthContext';
import { can } from '../auth/session';
import { Icon } from '../components/Icon';
import { CustomerFormDialog } from '../customers/CustomerFormDialog';
import { PaymentDialog } from '../customers/PaymentDialog';
import { SOURCE_LABEL, type CustomerRow, type Statement } from '../customers/types';
import { ApiError } from '../lib/api';
import { dateTime, fromIsoDate, shortDate } from '../lib/dates';
import { formatMoney, parse, ZERO } from '../lib/money';
import { useSync } from '../sync/SyncContext';

const iso = (d: Date) => d.toLocaleDateString('en-CA');
const monthStart = () => {
  const d = new Date();
  return iso(new Date(d.getFullYear(), d.getMonth(), 1));
};

/** صفحة العميل: الرصيد وسقف الدين، وكشف الحساب لفترة، وتسجيل دفعة وتعديل البيانات. */
export function CustomerPage() {
  const { id } = useParams();
  const { api, session } = useSession();
  const sync = useSync();
  const [from, setFrom] = useState(monthStart);
  const [to, setTo] = useState(() => iso(new Date()));
  const [statement, setStatement] = useState<Statement | null>(null);
  const [error, setError] = useState<ApiError | null>(null);
  const [loading, setLoading] = useState(true);
  const [dialog, setDialog] = useState<'pay' | 'edit' | null>(null);

  const load = useCallback(async () => {
    setLoading(true);
    setError(null);
    try {
      const body = await api.get<{ data: Statement }>(`/customers/${id}/statement`, { from, to });
      setStatement(body.data);
    } catch (e) {
      setError(e instanceof ApiError ? e : new ApiError('تعذر تحميل كشف الحساب.'));
    } finally {
      setLoading(false);
    }
  }, [api, id, from, to]);

  useEffect(() => {
    void load();
  }, [load, sync.lastSyncAt]);

  const customer: CustomerRow | undefined = statement?.customer;
  const balance = parse(customer?.balance);
  const limit = customer?.credit_limit != null ? parse(customer.credit_limit) : null;
  const usage = limit && limit.gt(ZERO) ? Math.min(100, balance.div(limit).mul(100).toNumber()) : null;

  return (
    <>
      <Link to="/customers" className="back-link">
        <Icon name="arrowLeft" size={18} />
        كل العملاء
      </Link>

      {error && !statement && (
        <div className="alert alert-warning">
          <Icon name={error.isOffline ? 'cloudOff' : 'alert'} size={20} />
          {error.isOffline ? 'كشف الحساب يحتاج اتصالاً بالخادم.' : error.message}
        </div>
      )}
      {!customer && !error && <div className="skeleton" style={{ height: 320 }} />}

      {customer && statement && (
        <>
          <div className="page-head">
            <div>
              <h1>{customer.name}</h1>
              <p>
                {customer.phone && <span className="num">{customer.phone}</span>}
                {customer.address && <> · {customer.address}</>}
              </p>
            </div>
            <div className="actions">
              <button type="button" className="btn btn-ghost" onClick={() => window.print()}>
                <Icon name="receipt" size={18} />
                طباعة الكشف
              </button>
              {can(session.user, 'customers.manage') && (
                <button type="button" className="btn btn-ghost" onClick={() => setDialog('edit')}>
                  <Icon name="user" size={18} />
                  تعديل
                </button>
              )}
              {can(session.user, 'payments.receive') && (
                <button type="button" className="btn btn-accent" onClick={() => setDialog('pay')}>
                  <Icon name="wallet" size={18} />
                  تسجيل دفعة
                </button>
              )}
            </div>
          </div>

          <div className="cust-cards">
            <section className={`hero small-hero ${balance.lt(ZERO) ? 'credit' : ''}`}>
              <div className="label">{balance.lt(ZERO) ? 'رصيد للعميل' : 'الدين الحالي'}</div>
              <div className="value num">
                {formatMoney(balance.abs(), { currency: null })}
                <small>₪</small>
              </div>
              {limit && (
                <div className="limit">
                  <div className="limit-bar" aria-hidden="true">
                    <span style={{ width: `${usage ?? 0}%` }} className={usage !== null && usage >= 100 ? 'over' : usage !== null && usage >= 80 ? 'near' : ''} />
                  </div>
                  <span>
                    سقف الدين <span className="num">{formatMoney(limit)}</span>
                  </span>
                </div>
              )}
            </section>
            <div className="card kpi">
              <span className="label">إجمالي المشتريات</span>
              <span className="value num">{formatMoney(customer.total_purchases)}</span>
            </div>
            <div className="card kpi">
              <span className="label">إجمالي المدفوع</span>
              <span className="value num">{formatMoney(customer.total_paid)}</span>
            </div>
          </div>

          <section className="card panel print-sheet" aria-label="كشف الحساب">
            <div className="print-only sheet-title">
              <strong>FreshMarket · كشف حساب</strong>
              <span>
                {customer.name} {customer.phone ? `· ${customer.phone}` : ''}
              </span>
              <span className="num">
                من {shortDate(fromIsoDate(statement.from))} إلى {shortDate(fromIsoDate(statement.to))}
              </span>
            </div>
            <div className="panel-head wrap no-print">
              <h2>كشف الحساب</h2>
              <div className="range">
                <label className="date-field">
                  <span>من</span>
                  <input type="date" className="input num" value={from} max={to} onChange={(e) => setFrom(e.target.value)} />
                </label>
                <label className="date-field">
                  <span>إلى</span>
                  <input type="date" className="input num" value={to} min={from} onChange={(e) => setTo(e.target.value)} />
                </label>
              </div>
            </div>

            <div className="table-scroll">
              <table className={`table ledger${loading ? ' dim' : ''}`}>
                <thead>
                  <tr>
                    <th>التاريخ</th>
                    <th>البيان</th>
                    <th className="end">مدين (عليه)</th>
                    <th className="end">دائن (له)</th>
                    <th className="end">الرصيد</th>
                  </tr>
                </thead>
                <tbody>
                  <tr className="opening">
                    <td data-label="التاريخ">{shortDate(fromIsoDate(statement.from))}</td>
                    <td data-label="البيان">رصيد سابق</td>
                    <td data-label="مدين" className="end" />
                    <td data-label="دائن" className="end" />
                    <td data-label="الرصيد" className="end num strong">
                      {formatMoney(statement.opening_balance)}
                    </td>
                  </tr>
                  {statement.entries.map((e) => (
                    <tr key={e.id}>
                      <td data-label="التاريخ" className="muted">
                        {dateTime(new Date(e.entry_date))}
                      </td>
                      <td data-label="البيان">
                        {e.source_type === 'sale' && e.source_id ? (
                          <Link to={`/invoices/${e.source_id}`}>{e.description ?? SOURCE_LABEL.sale}</Link>
                        ) : (
                          (e.description ?? SOURCE_LABEL[e.source_type] ?? e.source_type)
                        )}
                      </td>
                      <td data-label="مدين" className="end num debt">
                        {parse(e.debit).gt(ZERO) ? formatMoney(e.debit) : ''}
                      </td>
                      <td data-label="دائن" className="end num credit">
                        {parse(e.credit).gt(ZERO) ? formatMoney(e.credit) : ''}
                      </td>
                      <td data-label="الرصيد" className="end num strong">
                        {formatMoney(e.balance_after)}
                      </td>
                    </tr>
                  ))}
                  {statement.entries.length === 0 && (
                    <tr>
                      <td colSpan={5} className="muted center-cell">
                        لا حركات في هذه الفترة.
                      </td>
                    </tr>
                  )}
                </tbody>
                <tfoot>
                  <tr>
                    <td colSpan={2}>الإجمالي · الرصيد الختامي</td>
                    <td className="end num debt">{formatMoney(statement.total_debit)}</td>
                    <td className="end num credit">{formatMoney(statement.total_credit)}</td>
                    <td className="end num strong">{formatMoney(statement.closing_balance)}</td>
                  </tr>
                </tfoot>
              </table>
            </div>
          </section>

          {dialog === 'pay' && <PaymentDialog customer={customer} onClose={() => setDialog(null)} onDone={() => { setDialog(null); void load(); }} />}
          {dialog === 'edit' && (
            <CustomerFormDialog
              customer={customer}
              onClose={() => setDialog(null)}
              onSaved={() => {
                setDialog(null);
                void load();
              }}
            />
          )}
        </>
      )}
    </>
  );
}
