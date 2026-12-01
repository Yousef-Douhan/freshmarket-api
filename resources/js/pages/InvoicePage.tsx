import { useCallback, useEffect, useState } from 'react';
import { Link, useParams } from 'react-router';
import { useSession } from '../auth/AuthContext';
import { can } from '../auth/session';
import { Icon } from '../components/Icon';
import { Receipt } from '../invoices/Receipt';
import { ReturnDialog } from '../invoices/ReturnDialog';
import { statusOf, UNIT_SHORT, type Sale } from '../invoices/types';
import { VoidDialog } from '../invoices/VoidDialog';
import { ApiError } from '../lib/api';
import { dateTime } from '../lib/dates';
import { illustrationUrl, tintFor } from '../lib/illustrations';
import { formatMoney, formatQty, parse, ZERO } from '../lib/money';

/** تفاصيل الفاتورة: البنود والمبالغ والدفعات والمرتجعات، مع الطباعة والإلغاء والمرتجع حسب الصلاحية. */
export function InvoicePage() {
  const { id } = useParams();
  const { api, session } = useSession();
  const [sale, setSale] = useState<Sale | null>(null);
  const [error, setError] = useState<ApiError | null>(null);
  const [dialog, setDialog] = useState<'void' | 'return' | null>(null);

  const load = useCallback(async () => {
    setError(null);
    try {
      const body = await api.get<{ data: Sale }>(`/sales/${id}`);
      setSale(body.data);
    } catch (e) {
      setError(e instanceof ApiError ? e : new ApiError('تعذر تحميل الفاتورة.'));
    }
  }, [api, id]);

  useEffect(() => {
    void load();
  }, [load]);

  if (error) {
    return (
      <>
        <BackLink />
        <div className="alert alert-warning">
          <Icon name={error.isOffline ? 'cloudOff' : 'alert'} size={20} />
          {error.isOffline ? 'تفاصيل الفاتورة تحتاج اتصالاً بالخادم.' : error.message}
        </div>
      </>
    );
  }
  if (!sale) {
    return (
      <>
        <BackLink />
        <div className="skeleton" style={{ height: 320 }} />
      </>
    );
  }

  const st = statusOf(sale);
  const items = sale.items ?? [];
  const hasReturns = (sale.returns?.length ?? 0) > 0;
  const returnable = items.some((i) => parse(i.quantity).gt(parse(i.returned_quantity)));
  const canVoid = sale.status === 'completed' && !hasReturns && can(session.user, 'sales.void');
  const canReturn = sale.status === 'completed' && returnable && can(session.user, 'sales.return');

  return (
    <>
      <BackLink />
      <div className="page-head">
        <div>
          <h1 className="num" dir="ltr" style={{ textAlign: 'right' }}>
            {sale.invoice_no}
          </h1>
          <p>
            {dateTime(new Date(sale.sold_at))} · {sale.cashier?.name}
            {sale.created_offline ? ' · صدرت دون اتصال' : ''}
          </p>
        </div>
        <div className="actions">
          <span className={`tag big ${st.tone}`}>{st.label}</span>
          <button type="button" className="btn btn-ghost" onClick={() => window.print()}>
            <Icon name="receipt" size={18} />
            طباعة
          </button>
          {canReturn && (
            <button type="button" className="btn btn-ghost" onClick={() => setDialog('return')}>
              <Icon name="refresh" size={18} />
              مرتجع
            </button>
          )}
          {canVoid && (
            <button type="button" className="btn btn-ghost danger" onClick={() => setDialog('void')}>
              <Icon name="close" size={18} />
              إلغاء الفاتورة
            </button>
          )}
        </div>
      </div>

      {sale.status === 'voided' && (
        <div className="alert alert-danger" style={{ marginBottom: 16 }}>
          <Icon name="alert" size={20} />
          أُلغيت هذه الفاتورة{sale.voided_at ? ` في ${dateTime(new Date(sale.voided_at))}` : ''}. السبب: {sale.void_reason}
        </div>
      )}
      {sale.review_required && (
        <div className="alert alert-warning" style={{ marginBottom: 16 }}>
          <Icon name="shield" size={20} />
          تحتاج مراجعة المدير: صدرت دون اتصال بسعر أو دين خارج الصلاحيات.
        </div>
      )}

      <div className="invoice-grid">
        <section className="card panel" aria-label="البنود">
          <div className="panel-head">
            <h2>البنود</h2>
            <span className="muted">{items.length} صنف</span>
          </div>
          {items.map((item) => {
            const returned = parse(item.returned_quantity);
            return (
              <div className="list-row" key={item.id}>
                <span className="lead" style={{ background: tintFor(item.product_name_ar) }}>
                  <img src={illustrationUrl(item.product_name_ar)} alt="" />
                </span>
                <div className="grow">
                  <div className="title">{item.product_name_ar}</div>
                  <div className="sub">
                    <span className="num">{formatQty(item.quantity)}</span> {UNIT_SHORT[item.unit_code] ?? item.unit_code} ×{' '}
                    <span className="num">{formatMoney(item.unit_price)}</span>
                    {item.price_overridden && <span className="tag warn">سعر خاص</span>}
                    {returned.gt(ZERO) && (
                      <span className="tag muted">
                        مرتجع <span className="num">{formatQty(returned)}</span>
                      </span>
                    )}
                  </div>
                </div>
                <strong className="num">{formatMoney(item.line_total)}</strong>
              </div>
            );
          })}
        </section>

        <aside className="invoice-side">
          <section className="card panel" aria-label="المبالغ">
            <div className="panel-head">
              <h2>{sale.customer.name ?? 'عميل نقدي'}</h2>
              {sale.customer.phone && <span className="muted num">{sale.customer.phone}</span>}
            </div>
            <dl className="totals">
              {parse(sale.discount_amount).gt(ZERO) && (
                <>
                  <div>
                    <dt>المجموع</dt>
                    <dd className="num">{formatMoney(sale.subtotal)}</dd>
                  </div>
                  <div>
                    <dt>الخصم</dt>
                    <dd className="num">- {formatMoney(sale.discount_amount)}</dd>
                  </div>
                </>
              )}
              <div className="grand">
                <dt>الإجمالي</dt>
                <dd className="num">{formatMoney(sale.total)}</dd>
              </div>
              <div>
                <dt>المدفوع</dt>
                <dd className="num">{formatMoney(sale.paid_amount)}</dd>
              </div>
              {parse(sale.returned_amount).gt(ZERO) && (
                <div>
                  <dt>المرتجع</dt>
                  <dd className="num">{formatMoney(sale.returned_amount)}</dd>
                </div>
              )}
              <div className={parse(sale.balance_due).gt(ZERO) ? 'due' : ''}>
                <dt>المتبقي</dt>
                <dd className="num">{formatMoney(sale.balance_due)}</dd>
              </div>
            </dl>
          </section>

          {(sale.payments?.length ?? 0) > 0 && (
            <section className="card panel" aria-label="الدفعات">
              <div className="panel-head">
                <h2>الدفعات</h2>
              </div>
              {sale.payments!.map((p) => (
                <div className="list-row" key={p.receipt_no}>
                  <div className="grow">
                    <div className="title num">{p.receipt_no}</div>
                    <div className="sub">{dateTime(new Date(p.paid_at))}</div>
                  </div>
                  <strong className="num">{formatMoney(p.allocated)}</strong>
                </div>
              ))}
            </section>
          )}

          {hasReturns && (
            <section className="card panel" aria-label="المرتجعات">
              <div className="panel-head">
                <h2>المرتجعات</h2>
              </div>
              {sale.returns!.map((r) => (
                <div className="list-row" key={r.id}>
                  <div className="grow">
                    <div className="title num">{r.return_no}</div>
                    <div className="sub">
                      {dateTime(new Date(r.returned_at))} · أُعيد <span className="num">{formatMoney(r.refunded_amount)}</span>
                    </div>
                  </div>
                  <strong className="num">{formatMoney(r.total)}</strong>
                </div>
              ))}
            </section>
          )}
        </aside>
      </div>

      <Receipt sale={sale} branch={session.user.branchName} />

      {dialog === 'void' && <VoidDialog sale={sale} onClose={() => setDialog(null)} onDone={() => { setDialog(null); void load(); }} />}
      {dialog === 'return' && <ReturnDialog sale={sale} onClose={() => setDialog(null)} onDone={() => { setDialog(null); void load(); }} />}
    </>
  );
}

function BackLink() {
  return (
    <Link to="/invoices" className="back-link">
      <Icon name="arrowLeft" size={18} />
      كل الفواتير
    </Link>
  );
}
