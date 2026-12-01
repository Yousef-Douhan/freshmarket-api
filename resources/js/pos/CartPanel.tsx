import { useMemo, useState } from 'react';
import { useSession } from '../auth/AuthContext';
import { can } from '../auth/session';
import type { Customer } from '../db/db';
import { Icon } from '../components/Icon';
import { Modal } from '../components/Modal';
import { illustrationUrl, tintFor } from '../lib/illustrations';
import { D, formatMoney, formatQty, parse, toApi, tryParse, ZERO, type Dec } from '../lib/money';
import { useSync } from '../sync/SyncContext';
import { lineTotal, unitPrice, useCart, type CartLine } from './cart';
import { unitShort } from './catalog';
import { QuantityDialog } from './QuantityDialog';
import { CustomerPicker } from './CustomerPicker';
import { saveSale, SaleError, type SavedSale } from './saleWriter';

/**
 * الفاتورة والدفع: البنود، العميل، المبلغ المستلم، والباقي أو الدين.
 * على الكمبيوتر عمود ثابت بجانب المنتجات، وعلى الجوال شاشة كاملة فوق نقطة البيع.
 */
export function CartPanel({ onClose }: { onClose?: () => void }) {
  const { session } = useSession();
  const cart = useCart();
  const sync = useSync();
  const [customer, setCustomer] = useState<Customer | null>(null);
  const [receivedText, setReceivedText] = useState('');
  const [editing, setEditing] = useState<CartLine | null>(null);
  const [picking, setPicking] = useState(false);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [saved, setSaved] = useState<{ sale: SavedSale; customer: Customer | null } | null>(null);

  const total = cart.total;
  // الخانة الفارغة = المبلغ كاملاً (أسرع حالة: نقداً بلا باقٍ)
  const received = receivedText.trim() === '' ? total : tryParse(receivedText);
  const change = received && received.gt(total) ? received.sub(total) : ZERO;
  const due = received && received.lt(total) ? total.sub(received) : ZERO;

  const quick = useMemo(() => {
    const set = new Map<string, Dec>();
    for (const step of [10, 20, 50, 100, 200]) {
      const s = new D(step);
      const up = total.div(s).ceil().mul(s);
      if (up.gt(total)) set.set(up.toString(), up);
    }
    return Array.from(set.values()).slice(0, 4);
  }, [total]);

  const overLimit =
    customer?.credit_limit != null && due.gt(ZERO) && parse(customer.balance).add(due).gt(parse(customer.credit_limit));

  async function save() {
    if (!received || received.isNegative()) return setError('اكتب المبلغ المستلم بشكل صحيح.');
    if (due.gt(ZERO) && !customer) return setError('المبلغ المستلم أقل من الإجمالي. اختر عميلاً لتسجيل الباقي ديناً عليه.');
    if (due.gt(ZERO) && !can(session.user, 'sales.on_credit')) return setError('ليست لديك صلاحية البيع بالدين.');

    setSaving(true);
    setError(null);
    try {
      const sale = await saveSale({ lines: cart.lines, received, customer, deviceCode: session.deviceCode });
      setSaved({ sale, customer });
      cart.clear();
      setCustomer(null);
      setReceivedText('');
      void sync.syncNow();
    } catch (e) {
      setError(e instanceof SaleError ? e.message : `تعذر حفظ الفاتورة: ${String(e)}`);
    } finally {
      setSaving(false);
    }
  }

  return (
    <section className="cart" aria-label="الفاتورة">
      <header className="cart-head">
        {onClose && (
          <button type="button" className="icon-btn" onClick={onClose} aria-label="رجوع للمنتجات">
            <Icon name="arrowLeft" size={20} />
          </button>
        )}
        <h2>الفاتورة</h2>
        <span className="chip soft">{cart.lines.length} صنف</span>
        {cart.lines.length > 0 && (
          <button type="button" className="link-danger" onClick={() => cart.clear()}>
            إفراغ
          </button>
        )}
      </header>

      {cart.lines.length === 0 ? (
        <div className="cart-empty">
          <div className="art">
            <Icon name="cart" size={30} />
          </div>
          <strong>السلة فارغة</strong>
          <span className="muted">اضغط على منتج لإضافته.</span>
        </div>
      ) : (
        <>
          <ul className="cart-lines">
            {cart.lines.map((l) => (
              <li key={l.id}>
                <button type="button" className="line" onClick={() => setEditing(l)} aria-label={`تعديل ${l.productName}`}>
                  <span className="thumb" style={{ background: tintFor(l.productName) }}>
                    <img src={illustrationUrl(l.productName)} alt="" />
                  </span>
                  <span className="grow">
                    <strong>{l.productName}</strong>
                    <small className="muted">
                      <span className="num">{formatQty(l.quantity)}</span> {unitShort(l.unit)} × <span className="num">{formatMoney(unitPrice(l))}</span>
                    </small>
                  </span>
                  <span className="num line-total">{formatMoney(lineTotal(l))}</span>
                </button>
                <button type="button" className="line-remove" onClick={() => cart.remove(l.id)} aria-label={`حذف ${l.productName}`}>
                  <Icon name="close" size={18} />
                </button>
              </li>
            ))}
          </ul>

          <div className="cart-foot">
            <button type="button" className="customer" onClick={() => setPicking(true)}>
              <span className="avatar soft">
                <Icon name="user" size={18} />
              </span>
              <span className="grow">
                <strong>{customer?.name ?? 'عميل نقدي'}</strong>
                <small className="muted">
                  {customer ? `الرصيد الحالي ${formatMoney(customer.balance)}` : 'اضغط لاختيار عميل (للبيع بالدين)'}
                </small>
              </span>
              <Icon name="arrowLeft" size={18} />
            </button>

            <div className="total-row">
              <span>الإجمالي</span>
              <strong className="num">{formatMoney(total)}</strong>
            </div>

            <div className="field">
              <label htmlFor="received">المبلغ المستلم</label>
              <input
                id="received"
                className="input num"
                inputMode="decimal"
                dir="ltr"
                style={{ textAlign: 'right', paddingInline: 14 }}
                placeholder={toApi(total)}
                value={receivedText}
                onChange={(e) => {
                  setReceivedText(e.target.value);
                  setError(null);
                }}
                aria-invalid={receivedText !== '' && !tryParse(receivedText)}
              />
            </div>
            <div className="quick-cash">
              <button type="button" className={receivedText === '' ? 'on' : ''} onClick={() => setReceivedText('')}>
                المبلغ كاملاً
              </button>
              {quick.map((q) => (
                <button type="button" key={q.toString()} className="num" onClick={() => setReceivedText(q.toString())}>
                  {formatMoney(q, { scale: 0 })}
                </button>
              ))}
              {customer && (
                <button type="button" onClick={() => setReceivedText('0')}>
                  دين كامل
                </button>
              )}
            </div>

            {change.gt(ZERO) && (
              <div className="summary-row ok">
                <span>الباقي للعميل</span>
                <strong className="num">{formatMoney(change)}</strong>
              </div>
            )}
            {due.gt(ZERO) && (
              <div className="summary-row warn">
                <span>{customer ? `دين على ${customer.name}` : 'ينقص: اختر عميلاً للدين'}</span>
                <strong className="num">{formatMoney(due)}</strong>
              </div>
            )}
            {overLimit && (
              <div className="alert alert-warning">
                <Icon name="alert" size={18} />
                الرصيد بعد الفاتورة يتجاوز سقف الدين ({formatMoney(customer!.credit_limit!)})، وستُعلَّم للمراجعة.
              </div>
            )}
            {error && (
              <div className="alert alert-danger" role="alert">
                <Icon name="alert" size={18} />
                {error}
              </div>
            )}

            <button type="button" className="btn btn-accent btn-lg btn-block" onClick={() => void save()} disabled={saving || !received}>
              {saving ? <span className="spinner" /> : <>حفظ الفاتورة · <span className="num">{formatMoney(total)}</span></>}
            </button>
          </div>
        </>
      )}

      {editing && (
        <QuantityDialog productId={editing.productId} productName={editing.productName} editing={editing} onClose={() => setEditing(null)} />
      )}
      {picking && (
        <CustomerPicker
          onClose={() => setPicking(false)}
          onPick={(c) => {
            setCustomer(c);
            setPicking(false);
            setError(null);
          }}
        />
      )}
      {saved && <SavedDialog sale={saved.sale} customer={saved.customer} online={sync.online !== false} onClose={() => { setSaved(null); onClose?.(); }} />}
    </section>
  );
}

function SavedDialog({ sale, customer, online, onClose }: { sale: SavedSale; customer: Customer | null; online: boolean; onClose: () => void }) {
  return (
    <Modal
      title="تم حفظ الفاتورة"
      onClose={onClose}
      width={400}
      footer={
        <button type="button" className="btn btn-primary btn-lg btn-block" onClick={onClose} autoFocus>
          فاتورة جديدة
        </button>
      }
    >
      <div className="saved">
        <div className="saved-check">
          <Icon name="shield" size={34} />
        </div>
        <div className="num muted" dir="ltr">
          {sale.invoiceNo}
        </div>
        <dl>
          <div>
            <dt>الإجمالي</dt>
            <dd className="num">{formatMoney(sale.total)}</dd>
          </div>
          <div>
            <dt>المدفوع</dt>
            <dd className="num">{formatMoney(sale.paid)}</dd>
          </div>
          {sale.change.gt(ZERO) && (
            <div className="big">
              <dt>الباقي للعميل</dt>
              <dd className="num">{formatMoney(sale.change)}</dd>
            </div>
          )}
          {sale.due.gt(ZERO) && (
            <div className="big warn">
              <dt>دين على {customer?.name}</dt>
              <dd className="num">{formatMoney(sale.due)}</dd>
            </div>
          )}
        </dl>
        <p className="muted small">{online ? 'تُرفع للخادم الآن.' : 'دون اتصال: تُرفع للخادم تلقائياً عند عودة الإنترنت.'}</p>
      </div>
    </Modal>
  );
}
