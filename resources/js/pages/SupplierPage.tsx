import { useCallback, useEffect, useState } from 'react';
import { Link, useParams } from 'react-router';
import { useSession } from '../auth/AuthContext';
import { can } from '../auth/session';
import { Icon } from '../components/Icon';
import type { LedgerEntry } from '../customers/types';
import { ApiError } from '../lib/api';
import { dateTime, fromIsoDate, shortDate } from '../lib/dates';
import { formatMoney, parse, ZERO } from '../lib/money';
import { SupplierFormDialog, SupplierPaymentDialog } from '../purchases/SupplierDialogs';
import type { Supplier } from '../purchases/types';

interface Statement {
  supplier: Supplier;
  from: string;
  to: string;
  opening_balance: string;
  total_debit: string;
  total_credit: string;
  closing_balance: string;
  entries: LedgerEntry[];
}

const LABEL: Record<string, string> = {
  opening: 'رصيد افتتاحي',
  purchase: 'فاتورة شراء',
  purchase_void: 'إلغاء شراء',
  purchase_return: 'مرتجع شراء',
  payment: 'دفعة للمورد',
  payment_reversal: 'عكس دفعة',
  adjustment: 'تسوية',
};

const iso = (d: Date) => d.toLocaleDateString('en-CA');

/** صفحة المورد: المستحق له، وكشف الحساب، والدفع، والتعديل، وزر واتساب. */
export function SupplierPage() {
  const { id } = useParams();
  const { api, session } = useSession();
  const [from, setFrom] = useState(() => {
    const d = new Date();
    return iso(new Date(d.getFullYear(), d.getMonth(), 1));
  });
  const [to, setTo] = useState(() => iso(new Date()));
  const [st, setSt] = useState<Statement | null>(null);
  const [error, setError] = useState<ApiError | null>(null);
  const [dialog, setDialog] = useState<'pay' | 'edit' | null>(null);

  const load = useCallback(async () => {
    setError(null);
    try {
      const res = await api.get<{ data: Statement }>(`/suppliers/${id}/statement`, { from, to });
      setSt(res.data);
    } catch (e) {
      setError(e instanceof ApiError ? e : new ApiError('تعذر التحميل.'));
    }
  }, [api, id, from, to]);

  useEffect(() => {
    void load();
  }, [load]);

  const s = st?.supplier;
  const balance = parse(s?.balance);
  const wa = s?.whatsapp ?? s?.phone;

  return (
    <>
      <Link to="/purchases" className="back-link">
        <Icon name="arrowLeft" size={18} />
        المشتريات والموردون
      </Link>
      {error && !st && <div className="alert alert-warning">{error.isOffline ? 'تحتاج اتصالاً بالخادم.' : error.message}</div>}
      {!st && !error && <div className="skeleton" style={{ height: 300 }} />}

      {s && st && (
        <>
          <div className="page-head">
            <div>
              <h1>{s.name}</h1>
              <p>{[s.contact_person, s.phone, s.address].filter(Boolean).join(' · ')}</p>
            </div>
            <div className="actions">
              {wa && (
                <a className="btn btn-ghost" href={`https://wa.me/${wa.replace(/^0/, '970').replace(/\D/g, '')}`} target="_blank" rel="noreferrer">
                  واتساب
                </a>
              )}
              <button type="button" className="btn btn-ghost" onClick={() => window.print()}>
                <Icon name="receipt" size={18} />
                طباعة الكشف
              </button>
              {can(session.user, 'suppliers.manage') && (
                <button type="button" className="btn btn-ghost" onClick={() => setDialog('edit')}>
                  تعديل
                </button>
              )}
              {can(session.user, 'suppliers.pay') && (
                <button type="button" className="btn btn-accent" onClick={() => setDialog('pay')}>
                  <Icon name="wallet" size={18} />
                  دفع للمورد
                </button>
              )}
            </div>
          </div>

          <div className="cust-cards">
            <section className={`hero small-hero ${balance.lt(ZERO) ? 'credit' : ''}`}>
              <div className="label">{balance.lt(ZERO) ? 'رصيد لنا عنده' : 'المستحق له'}</div>
              <div className="value num">
                {formatMoney(balance.abs(), { currency: null })}
                <small>₪</small>
              </div>
            </section>
            <div className="card kpi">
              <span className="label">إجمالي المشتريات</span>
              <span className="value num">{formatMoney(s.total_purchases)}</span>
            </div>
            <div className="card kpi">
              <span className="label">إجمالي المدفوع</span>
              <span className="value num">{formatMoney(s.total_paid)}</span>
            </div>
          </div>

          <section className="card panel print-sheet">
            <div className="print-only sheet-title">
              <strong>FreshMarket · كشف حساب مورد</strong>
              <span>{s.name}</span>
              <span className="num">
                من {shortDate(fromIsoDate(st.from))} إلى {shortDate(fromIsoDate(st.to))}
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
              <table className="table ledger">
                <thead>
                  <tr>
                    <th>التاريخ</th>
                    <th>البيان</th>
                    <th className="end">مدين</th>
                    <th className="end">دائن</th>
                    <th className="end">الرصيد</th>
                  </tr>
                </thead>
                <tbody>
                  <tr className="opening">
                    <td data-label="التاريخ">{shortDate(fromIsoDate(st.from))}</td>
                    <td data-label="البيان">رصيد سابق</td>
                    <td data-label="مدين" className="end" />
                    <td data-label="دائن" className="end" />
                    <td data-label="الرصيد" className="end num strong">
                      {formatMoney(st.opening_balance)}
                    </td>
                  </tr>
                  {st.entries.map((e) => (
                    <tr key={e.id}>
                      <td data-label="التاريخ" className="muted">
                        {dateTime(new Date(e.entry_date))}
                      </td>
                      <td data-label="البيان">
                        {e.source_type === 'purchase' && e.source_id ? (
                          <Link to={`/purchases/${e.source_id}`}>{e.description ?? LABEL.purchase}</Link>
                        ) : (
                          (e.description ?? LABEL[e.source_type] ?? e.source_type)
                        )}
                      </td>
                      <td data-label="مدين" className="end num">
                        {parse(e.debit).gt(ZERO) ? formatMoney(e.debit) : ''}
                      </td>
                      <td data-label="دائن" className="end num">
                        {parse(e.credit).gt(ZERO) ? formatMoney(e.credit) : ''}
                      </td>
                      <td data-label="الرصيد" className="end num strong">
                        {formatMoney(e.balance_after)}
                      </td>
                    </tr>
                  ))}
                  {st.entries.length === 0 && (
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
                    <td className="end num">{formatMoney(st.total_debit)}</td>
                    <td className="end num">{formatMoney(st.total_credit)}</td>
                    <td className="end num strong">{formatMoney(st.closing_balance)}</td>
                  </tr>
                </tfoot>
              </table>
            </div>
          </section>

          {dialog === 'pay' && <SupplierPaymentDialog supplier={s} onClose={() => setDialog(null)} onDone={() => { setDialog(null); void load(); }} />}
          {dialog === 'edit' && <SupplierFormDialog supplier={s} onClose={() => setDialog(null)} onSaved={() => { setDialog(null); void load(); }} />}
        </>
      )}
    </>
  );
}
