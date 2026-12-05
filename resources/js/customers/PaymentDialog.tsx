import { useState } from 'react';
import { useLiveQuery } from 'dexie-react-hooks';
import { useSession } from '../auth/AuthContext';
import { db } from '../db/db';
import { Icon } from '../components/Icon';
import { Modal } from '../components/Modal';
import { ApiError } from '../lib/api';
import { formatMoney, parse, toApi, tryParse, ZERO } from '../lib/money';
import { uuid } from '../lib/uuid';
import { useSync } from '../sync/SyncContext';
import type { CustomerRow } from './types';

interface Done {
  receiptNo: string | null;
  amount: string;
  balanceAfter: string;
  offline: boolean;
}

/**
 * تسجيل دفعة من عميل (القسم 7.6). الخادم يوزّعها على أقدم فواتيره، والزائد يبقى رصيداً له.
 * دون اتصال: تُحفظ في الصندوق الصادر وتُرفع لاحقاً بنفس الـ uuid، فلا تتكرر.
 */
export function PaymentDialog({ customer, onClose, onDone }: { customer: CustomerRow; onClose: () => void; onDone: () => void }) {
  const { api } = useSession();
  const sync = useSync();
  const methods = useLiveQuery(async () => (await db.payment_methods.toArray()).filter((m) => m.is_active).sort((a, b) => a.sort_order - b.sort_order), [], []);
  const balance = parse(customer.balance);
  const [amountText, setAmountText] = useState(balance.gt(ZERO) ? toApi(balance) : '');
  const [methodId, setMethodId] = useState<number | null>(null);
  const [notes, setNotes] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [done, setDone] = useState<Done | null>(null);

  const parsed = tryParse(amountText);
  const amount = parsed && parsed.gt(ZERO) && parsed.decimalPlaces() <= 2 ? parsed : null;
  const valid = amount !== null;
  const method = methods.find((m) => m.id === methodId) ?? methods.find((m) => m.code === 'cash') ?? methods[0];
  const after = amount ? balance.sub(amount) : balance;

  async function submit() {
    if (!amount || !method) return;
    setBusy(true);
    setError(null);
    const id = uuid();
    const payload = { uuid: id, customer_id: customer.id, payment_method_id: method.id, amount: toApi(amount), notes: notes.trim() || null };
    try {
      const res = await api.post<{ data: { receipt_no: string; amount: string; customer_balance_after?: string } }>('/payments', payload);
      setDone({ receiptNo: res.data.receipt_no, amount: res.data.amount, balanceAfter: res.data.customer_balance_after ?? toApi(after), offline: false });
    } catch (e) {
      if (e instanceof ApiError && e.isOffline) {
        // دون اتصال: في الصندوق الصادر، ورصيد العميل المحلي ينقص فوراً
        const now = new Date().toISOString();
        await db.transaction('rw', db.outbox, db.customers, async () => {
          await db.outbox.add({
            operation_uuid: uuid(),
            entity: 'payment',
            action: 'create',
            entity_uuid: id,
            payload: { ...payload, paid_at: now },
            status: 'pending',
            attempts: 0,
            last_error: null,
            server_id: null,
            summary: { total: toApi(amount), customer: customer.name },
            created_at: now,
            updated_at: now,
          });
          const local = await db.customers.get(customer.id);
          if (local) await db.customers.update(customer.id, { balance: toApi(parse(local.balance).sub(amount)) });
        });
        setDone({ receiptNo: null, amount: toApi(amount), balanceAfter: toApi(after), offline: true });
      } else {
        setError(e instanceof ApiError ? e.field('amount') ?? e.message : 'تعذر تسجيل الدفعة.');
      }
    } finally {
      setBusy(false);
    }
  }

  if (done) {
    return (
      <Modal
        title="تم تسجيل الدفعة"
        onClose={onDone}
        width={400}
        footer={
          <div className="foot-row">
            {!done.offline && (
              <button type="button" className="btn btn-ghost" onClick={() => window.print()}>
                <Icon name="receipt" size={18} />
                طباعة الإيصال
              </button>
            )}
            <button type="button" className="btn btn-primary grow" onClick={onDone} autoFocus>
              تم
            </button>
          </div>
        }
      >
        <div className="saved">
          <div className="saved-check">
            <Icon name="wallet" size={32} />
          </div>
          {done.receiptNo && (
            <div className="num muted" dir="ltr">
              {done.receiptNo}
            </div>
          )}
          <dl>
            <div className="big">
              <dt>المبلغ المستلم</dt>
              <dd className="num">{formatMoney(done.amount)}</dd>
            </div>
            <div>
              <dt>رصيد {customer.name} بعد الدفعة</dt>
              <dd className="num">{formatMoney(done.balanceAfter)}</dd>
            </div>
          </dl>
          {done.offline && <p className="muted small">دون اتصال: تُرفع للخادم تلقائياً، ويصدر رقم الإيصال بعدها.</p>}
        </div>
        <div className="receipt" aria-hidden="true">
          <div className="r-head">
            <strong>FreshMarket</strong>
            <span>إيصال قبض</span>
          </div>
          <div className="r-meta">
            <span>رقم الإيصال</span>
            <span className="num">{done.receiptNo}</span>
          </div>
          <div className="r-meta">
            <span>العميل</span>
            <span>{customer.name}</span>
          </div>
          <div className="r-meta">
            <span>التاريخ</span>
            <span className="num">{new Date().toLocaleString('ar-u-nu-latn')}</span>
          </div>
          <div className="r-total">
            <span>المبلغ</span>
            <span className="num">{formatMoney(done.amount)}</span>
          </div>
          <div className="r-meta">
            <span>الرصيد بعد الدفعة</span>
            <span className="num">{formatMoney(done.balanceAfter)}</span>
          </div>
          <div className="r-foot">شكراً لكم</div>
        </div>
      </Modal>
    );
  }

  return (
    <Modal
      title={`دفعة من ${customer.name}`}
      onClose={onClose}
      footer={
        <button type="button" className="btn btn-primary btn-lg btn-block" disabled={busy || !valid || !method} onClick={() => void submit()}>
          {busy ? <span className="spinner" /> : <>تسجيل الدفعة{amount && <>{' · '}<span className="num">{formatMoney(amount)}</span></>}</>}
        </button>
      }
    >
      <div className="form-stack">
        <div className="balance-strip">
          <span>الرصيد الحالي</span>
          <strong className={`num ${balance.gt(ZERO) ? 'debt' : ''}`}>{formatMoney(balance)}</strong>
        </div>

        <div className="field">
          <label htmlFor="pay-amount">المبلغ</label>
          <input
            id="pay-amount"
            className="input plain num big-input"
            dir="ltr"
            inputMode="decimal"
            value={amountText}
            onChange={(e) => {
              setAmountText(e.target.value);
              setError(null);
            }}
            onFocus={(e) => e.target.select()}
            autoFocus
          />
          <div className="quick-cash">
            {balance.gt(ZERO) && (
              <button type="button" onClick={() => setAmountText(toApi(balance))}>
                كامل الدين
              </button>
            )}
            {[50, 100, 200].map((v) => (
              <button type="button" key={v} className="num" onClick={() => setAmountText(String(v))}>
                {formatMoney(v, { scale: 0 })}
              </button>
            ))}
          </div>
        </div>

        {methods.length > 1 && (
          <fieldset className="radio-cards inline">
            <legend>طريقة الدفع</legend>
            {methods.map((m) => (
              <label key={m.id} className={method?.id === m.id ? 'on' : ''}>
                <input type="radio" name="method" checked={method?.id === m.id} onChange={() => setMethodId(m.id)} />
                <strong>{m.name_ar}</strong>
              </label>
            ))}
          </fieldset>
        )}

        <div className="field">
          <label htmlFor="pay-notes">ملاحظة (اختياري)</label>
          <input id="pay-notes" className="input plain" value={notes} onChange={(e) => setNotes(e.target.value)} />
        </div>

        {valid && (
          <div className={`summary-row ${after.isNegative() ? 'ok' : 'warn'}`}>
            <span>{after.isNegative() ? 'يبقى رصيداً للعميل' : 'الرصيد بعد الدفعة'}</span>
            <strong className="num">{formatMoney(after.abs())}</strong>
          </div>
        )}
        {error && (
          <div className="alert alert-danger" role="alert">
            <Icon name="alert" size={18} />
            {error}
          </div>
        )}
        {sync.online === false && <p className="muted small">دون اتصال: الدفعة تُحفظ على الجهاز وتُرفع لاحقاً.</p>}
      </div>
    </Modal>
  );
}
