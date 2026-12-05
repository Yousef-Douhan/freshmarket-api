import { useCallback, useEffect, useState } from 'react';
import { Link, useParams } from 'react-router';
import { useLiveQuery } from 'dexie-react-hooks';
import { useSession } from '../auth/AuthContext';
import { can } from '../auth/session';
import { Icon } from '../components/Icon';
import { Modal } from '../components/Modal';
import { db } from '../db/db';
import { UNIT_SHORT } from '../invoices/types';
import { ApiError } from '../lib/api';
import { dateTime } from '../lib/dates';
import { illustrationUrl, tintFor } from '../lib/illustrations';
import { formatMoney, formatQty, parse, ZERO } from '../lib/money';
import { purchaseStatus, type Purchase } from '../purchases/types';
import { useSync } from '../sync/SyncContext';

/** تفاصيل فاتورة الشراء: الأصناف وتكلفتها الفعلية بعد توزيع النقل، والمبالغ، والإلغاء. */
export function PurchasePage() {
  const { id } = useParams();
  const { api, session } = useSession();
  const [purchase, setPurchase] = useState<Purchase | null>(null);
  const [error, setError] = useState<ApiError | null>(null);
  const [voiding, setVoiding] = useState(false);
  const names = useLiveQuery(async () => new Map((await db.products.toArray()).map((p) => [p.id, p.name_ar])), [], new Map<number, string>());
  const showCost = can(session.user, 'reports.financial') || can(session.user, 'purchases.manage');

  const load = useCallback(async () => {
    try {
      const res = await api.get<{ data: Purchase }>(`/purchases/${id}`);
      setPurchase(res.data);
    } catch (e) {
      setError(e instanceof ApiError ? e : new ApiError('تعذر التحميل.'));
    }
  }, [api, id]);

  useEffect(() => {
    void load();
  }, [load]);

  if (!purchase) {
    return (
      <>
        <Link to="/purchases" className="back-link">
          <Icon name="arrowLeft" size={18} />
          المشتريات
        </Link>
        {error ? <div className="alert alert-warning">{error.isOffline ? 'تحتاج اتصالاً بالخادم.' : error.message}</div> : <div className="skeleton" style={{ height: 300 }} />}
      </>
    );
  }

  const st = purchaseStatus(purchase);
  const extra = parse(purchase.extra_costs);

  return (
    <>
      <Link to="/purchases" className="back-link">
        <Icon name="arrowLeft" size={18} />
        المشتريات
      </Link>
      <div className="page-head">
        <div>
          <h1 className="num" dir="ltr" style={{ textAlign: 'right' }}>
            {purchase.purchase_no}
          </h1>
          <p>
            {purchase.supplier && <Link to={`/suppliers/${purchase.supplier.id}`}>{purchase.supplier.name}</Link>} · {dateTime(new Date(purchase.purchased_at))}
            {purchase.supplier_invoice_no ? ` · فاتورة المورد ${purchase.supplier_invoice_no}` : ''}
          </p>
        </div>
        <div className="actions">
          <span className={`tag big ${st.tone}`}>{st.label}</span>
          {purchase.status === 'received' && can(session.user, 'purchases.void') && (
            <button type="button" className="btn btn-ghost danger" onClick={() => setVoiding(true)}>
              <Icon name="close" size={18} />
              إلغاء الفاتورة
            </button>
          )}
        </div>
      </div>

      {purchase.status === 'voided' && (
        <div className="alert alert-danger" style={{ marginBottom: 14 }}>
          <Icon name="alert" size={20} />
          أُلغيت هذه الفاتورة. السبب: {purchase.void_reason}
        </div>
      )}

      <div className="invoice-grid">
        <section className="card panel">
          <div className="panel-head">
            <h2>الأصناف</h2>
            <span className="muted">{purchase.items?.length ?? 0} صنف</span>
          </div>
          {(purchase.items ?? []).map((i) => {
            const name = names.get(i.product_id) ?? `منتج #${i.product_id}`;
            const landedDiff = parse(i.landed_unit_cost).sub(parse(i.unit_cost));
            return (
              <div className="list-row" key={i.id}>
                <span className="lead" style={{ background: tintFor(name) }}>
                  <img src={illustrationUrl(name)} alt="" />
                </span>
                <div className="grow">
                  <div className="title">{name}</div>
                  <div className="sub">
                    <span className="num">{formatQty(i.quantity)}</span> {UNIT_SHORT[i.unit_code] ?? i.unit_code} × <span className="num">{formatMoney(i.unit_cost)}</span>
                    {showCost && landedDiff.gt(ZERO) && (
                      <>
                        {' · '}التكلفة الفعلية <span className="num">{formatMoney(i.landed_unit_cost, { scale: 4 })}</span>
                      </>
                    )}
                    {i.expiry_date && <> · ينتهي {i.expiry_date}</>}
                  </div>
                </div>
                <strong className="num">{formatMoney(i.line_total)}</strong>
              </div>
            );
          })}
        </section>

        <aside className="card panel">
          <dl className="totals">
            <div>
              <dt>المجموع</dt>
              <dd className="num">{formatMoney(purchase.subtotal)}</dd>
            </div>
            {parse(purchase.discount_amount).gt(ZERO) && (
              <div>
                <dt>خصم المورد</dt>
                <dd className="num">- {formatMoney(purchase.discount_amount)}</dd>
              </div>
            )}
            {extra.gt(ZERO) && (
              <div>
                <dt>نقل وتحميل</dt>
                <dd className="num">+ {formatMoney(extra)}</dd>
              </div>
            )}
            <div className="grand">
              <dt>الإجمالي</dt>
              <dd className="num">{formatMoney(purchase.total)}</dd>
            </div>
            <div>
              <dt>المدفوع</dt>
              <dd className="num">{formatMoney(purchase.paid_amount)}</dd>
            </div>
            <div className={parse(purchase.balance_due).gt(ZERO) ? 'due' : ''}>
              <dt>المتبقي للمورد</dt>
              <dd className="num">{formatMoney(purchase.balance_due)}</dd>
            </div>
          </dl>
          {purchase.notes && <p className="muted small">{purchase.notes}</p>}
        </aside>
      </div>

      {voiding && <VoidPurchaseDialog purchase={purchase} onClose={() => setVoiding(false)} onDone={() => { setVoiding(false); void load(); }} />}
    </>
  );
}

function VoidPurchaseDialog({ purchase, onClose, onDone }: { purchase: Purchase; onClose: () => void; onDone: () => void }) {
  const { api } = useSession();
  const sync = useSync();
  const [reason, setReason] = useState('');
  const [refund, setRefund] = useState<'cash' | 'account'>('account');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const paid = parse(purchase.paid_amount);

  async function submit() {
    setBusy(true);
    setError(null);
    try {
      await api.post(`/purchases/${purchase.id}/void`, { reason: reason.trim(), refund_method: refund });
      void sync.syncNow();
      onDone();
    } catch (e) {
      setError(e instanceof ApiError ? e.message : 'تعذر الإلغاء.');
    } finally {
      setBusy(false);
    }
  }

  return (
    <Modal
      title="إلغاء فاتورة الشراء"
      onClose={onClose}
      footer={
        <button type="button" className="btn btn-danger btn-lg btn-block" disabled={busy || reason.trim().length < 3} onClick={() => void submit()}>
          {busy ? <span className="spinner" /> : 'تأكيد الإلغاء'}
        </button>
      }
    >
      <div className="form-stack">
        <div className="alert alert-warning">
          <Icon name="alert" size={20} />
          تخرج الكميات من المخزون، ويُلغى المستحق للمورد. الإلغاء نهائي.
        </div>
        <div className="field">
          <label htmlFor="pv-reason">السبب</label>
          <input id="pv-reason" className="input plain" value={reason} onChange={(e) => setReason(e.target.value)} autoFocus />
        </div>
        {paid.gt(ZERO) && (
          <fieldset className="radio-cards">
            <legend>
              المبلغ المدفوع <span className="num">{formatMoney(paid)}</span>
            </legend>
            <label className={refund === 'cash' ? 'on' : ''}>
              <input type="radio" name="pv-refund" checked={refund === 'cash'} onChange={() => setRefund('cash')} />
              <strong>استرداده نقداً من المورد</strong>
              <small>يعود للصندوق.</small>
            </label>
            <label className={refund === 'account' ? 'on' : ''}>
              <input type="radio" name="pv-refund" checked={refund === 'account'} onChange={() => setRefund('account')} />
              <strong>يبقى رصيداً لنا عند المورد</strong>
              <small>يُخصم من مشترياتنا القادمة.</small>
            </label>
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
