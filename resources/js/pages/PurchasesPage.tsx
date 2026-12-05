import { useCallback, useEffect, useState } from 'react';
import { Link, useNavigate } from 'react-router';
import { useSession } from '../auth/AuthContext';
import { can } from '../auth/session';
import { Icon } from '../components/Icon';
import { ApiError } from '../lib/api';
import { dateTime } from '../lib/dates';
import { formatMoney, parse, ZERO } from '../lib/money';
import { SupplierFormDialog } from '../purchases/SupplierDialogs';
import { purchaseStatus, type Purchase, type Supplier } from '../purchases/types';

type Tab = 'purchases' | 'suppliers';

/** المشتريات والموردون في صفحة واحدة بتبويبين. */
export function PurchasesPage() {
  const { api, session } = useSession();
  const navigate = useNavigate();
  const [tab, setTab] = useState<Tab>('purchases');
  const [purchases, setPurchases] = useState<Purchase[]>([]);
  const [suppliers, setSuppliers] = useState<Supplier[]>([]);
  const [totalPayable, setTotalPayable] = useState('0');
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<ApiError | null>(null);
  const [adding, setAdding] = useState(false);

  const load = useCallback(async () => {
    setLoading(true);
    setError(null);
    try {
      const [p, s] = await Promise.all([
        api.get<{ data: Purchase[] }>('/purchases', { per_page: 50 }),
        api.get<{ data: Supplier[]; meta: { total_payable?: string | string[] } }>('/suppliers', { per_page: 200 }),
      ]);
      setPurchases(p.data);
      setSuppliers(s.data);
      const t = s.meta.total_payable;
      setTotalPayable(String(Array.isArray(t) ? t[t.length - 1] : (t ?? '0')));
    } catch (e) {
      setError(e instanceof ApiError ? e : new ApiError('تعذر التحميل.'));
    } finally {
      setLoading(false);
    }
  }, [api]);

  useEffect(() => {
    void load();
  }, [load]);

  return (
    <>
      <div className="page-head">
        <div>
          <h1>المشتريات</h1>
          <p>
            مستحق للموردين <span className="num debt">{formatMoney(totalPayable)}</span>
          </p>
        </div>
        <div className="actions">
          {can(session.user, 'suppliers.manage') && (
            <button type="button" className="btn btn-ghost" onClick={() => setAdding(true)}>
              <Icon name="plus" size={18} />
              مورد جديد
            </button>
          )}
          {can(session.user, 'purchases.manage') && (
            <Link to="/purchases/new" className="btn btn-accent">
              <Icon name="truck" size={18} />
              فاتورة شراء
            </Link>
          )}
        </div>
      </div>

      <div className="segmented tabs" role="tablist">
        <button type="button" role="tab" aria-selected={tab === 'purchases'} className={tab === 'purchases' ? 'on' : ''} onClick={() => setTab('purchases')}>
          فواتير الشراء
        </button>
        <button type="button" role="tab" aria-selected={tab === 'suppliers'} className={tab === 'suppliers' ? 'on' : ''} onClick={() => setTab('suppliers')}>
          الموردون <small className="num">{suppliers.length}</small>
        </button>
      </div>

      {error && (
        <div className="alert alert-warning" role="alert" style={{ marginBottom: 12 }}>
          <Icon name={error.isOffline ? 'cloudOff' : 'alert'} size={20} />
          {error.isOffline ? 'المشتريات تحتاج اتصالاً بالخادم.' : error.message}
        </div>
      )}

      {loading ? (
        <div className="skeleton" style={{ height: 300 }} />
      ) : tab === 'purchases' ? (
        purchases.length === 0 ? (
          <div className="card empty">
            <div className="art">
              <Icon name="truck" size={30} />
            </div>
            <h2>لا فواتير شراء بعد</h2>
            <p style={{ margin: 0 }}>سجّل بضاعة الصباح من الحسبة بزر «فاتورة شراء».</p>
          </div>
        ) : (
          <div className="card table-card">
            <table className="table">
              <thead>
                <tr>
                  <th>رقم الشراء</th>
                  <th>المورد</th>
                  <th>التاريخ</th>
                  <th className="end">الإجمالي</th>
                  <th className="end">المتبقي</th>
                  <th>الحالة</th>
                </tr>
              </thead>
              <tbody>
                {purchases.map((p) => {
                  const st = purchaseStatus(p);
                  return (
                    <tr key={p.id} className={`clickable${p.status === 'voided' ? ' voided' : ''}`} onClick={() => navigate(`/purchases/${p.id}`)}>
                      <td data-label="رقم الشراء">
                        <Link to={`/purchases/${p.id}`} className="num strong" onClick={(e) => e.stopPropagation()}>
                          {p.purchase_no}
                        </Link>
                        {p.supplier_invoice_no && <small className="muted block num">فاتورة المورد {p.supplier_invoice_no}</small>}
                      </td>
                      <td data-label="المورد">{p.supplier?.name}</td>
                      <td data-label="التاريخ" className="muted">
                        {dateTime(new Date(p.purchased_at))}
                      </td>
                      <td data-label="الإجمالي" className="end num strong">
                        {formatMoney(p.total)}
                      </td>
                      <td data-label="المتبقي" className={`end num ${parse(p.balance_due).gt(ZERO) ? 'debt' : 'muted'}`}>
                        {formatMoney(p.balance_due)}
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
      ) : suppliers.length === 0 ? (
        <div className="card empty">
          <div className="art">
            <Icon name="users" size={30} />
          </div>
          <h2>لا موردين بعد</h2>
        </div>
      ) : (
        <div className="card table-card">
          <table className="table">
            <thead>
              <tr>
                <th>المورد</th>
                <th>الهاتف</th>
                <th className="end">المستحق له</th>
                <th className="end">إجمالي المشتريات</th>
                <th>آخر حركة</th>
              </tr>
            </thead>
            <tbody>
              {suppliers.map((s) => {
                const bal = parse(s.balance);
                return (
                  <tr key={s.id} className="clickable" onClick={() => navigate(`/suppliers/${s.id}`)}>
                    <td data-label="المورد">
                      <Link to={`/suppliers/${s.id}`} className="strong" onClick={(e) => e.stopPropagation()}>
                        {s.name}
                      </Link>
                      {s.contact_person && <small className="muted block">{s.contact_person}</small>}
                    </td>
                    <td data-label="الهاتف" className="num muted">
                      {s.phone ?? '—'}
                    </td>
                    <td data-label="المستحق له" className={`end num strong ${bal.gt(ZERO) ? 'debt' : 'muted'}`}>
                      {formatMoney(bal)}
                    </td>
                    <td data-label="إجمالي المشتريات" className="end num muted">
                      {formatMoney(s.total_purchases)}
                    </td>
                    <td data-label="آخر حركة" className="muted">
                      {s.last_activity_at ? dateTime(new Date(s.last_activity_at)) : '—'}
                    </td>
                  </tr>
                );
              })}
            </tbody>
          </table>
        </div>
      )}

      {adding && (
        <SupplierFormDialog
          onClose={() => setAdding(false)}
          onSaved={(s) => {
            setAdding(false);
            navigate(`/suppliers/${s.id}`);
          }}
        />
      )}
    </>
  );
}
