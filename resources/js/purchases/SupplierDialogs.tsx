import { useState, type ReactNode } from 'react';
import { useLiveQuery } from 'dexie-react-hooks';
import { useSession } from '../auth/AuthContext';
import { db } from '../db/db';
import { Icon } from '../components/Icon';
import { Modal } from '../components/Modal';
import { ApiError } from '../lib/api';
import { formatMoney, parse, toApi, tryParse, westernDigits, ZERO } from '../lib/money';
import { uuid } from '../lib/uuid';
import type { Supplier } from './types';

/** إضافة مورد أو تعديله. */
export function SupplierFormDialog({ supplier, onClose, onSaved }: { supplier?: Supplier; onClose: () => void; onSaved: (s: Supplier) => void }) {
  const { api } = useSession();
  const [name, setName] = useState(supplier?.name ?? '');
  const [phone, setPhone] = useState(supplier?.phone ?? '');
  const [whatsapp, setWhatsapp] = useState(supplier?.whatsapp ?? '');
  const [contact, setContact] = useState(supplier?.contact_person ?? '');
  const [address, setAddress] = useState(supplier?.address ?? '');
  const [opening, setOpening] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<ApiError | null>(null);

  async function submit() {
    setBusy(true);
    setError(null);
    const clean = (v: string) => westernDigits(v).replace(/[\s-]/g, '') || null;
    const body: Record<string, unknown> = {
      name: name.trim(),
      phone: clean(phone),
      whatsapp: clean(whatsapp),
      contact_person: contact.trim() || null,
      address: address.trim() || null,
    };
    if (!supplier && opening.trim()) body.opening_balance = westernDigits(opening.trim());
    try {
      const res = supplier
        ? await api.put<{ data: Supplier }>(`/suppliers/${supplier.id}`, body)
        : await api.post<{ data: Supplier }>('/suppliers', { uuid: uuid(), ...body });
      onSaved(res.data);
    } catch (e) {
      setError(e instanceof ApiError ? e : new ApiError('تعذر الحفظ.'));
    } finally {
      setBusy(false);
    }
  }

  const f = (k: string) => error?.field(k);
  return (
    <Modal
      title={supplier ? 'تعديل المورد' : 'مورد جديد'}
      onClose={onClose}
      footer={
        <button type="button" className="btn btn-primary btn-lg btn-block" disabled={busy || !name.trim()} onClick={() => void submit()}>
          {busy ? <span className="spinner" /> : 'حفظ'}
        </button>
      }
    >
      <div className="form-stack">
        <Field label="الاسم" error={f('name')}>
          <input className="input plain" value={name} onChange={(e) => setName(e.target.value)} autoFocus />
        </Field>
        <div className="two-cols">
          <Field label="الهاتف" error={f('phone')}>
            <input className="input plain num" dir="ltr" inputMode="tel" value={phone} onChange={(e) => setPhone(e.target.value)} />
          </Field>
          <Field label="واتساب" error={f('whatsapp')}>
            <input className="input plain num" dir="ltr" inputMode="tel" value={whatsapp} onChange={(e) => setWhatsapp(e.target.value)} />
          </Field>
        </div>
        <Field label="الشخص المسؤول">
          <input className="input plain" value={contact} onChange={(e) => setContact(e.target.value)} />
        </Field>
        <Field label="العنوان">
          <input className="input plain" value={address} onChange={(e) => setAddress(e.target.value)} placeholder="مثلاً: الحسبة المركزية" />
        </Field>
        {!supplier && (
          <Field label="رصيد افتتاحي مستحق له (₪)" error={f('opening_balance')}>
            <input className="input plain num" dir="ltr" inputMode="decimal" value={opening} onChange={(e) => setOpening(e.target.value)} />
          </Field>
        )}
        {error && Object.keys(error.fieldErrors).length === 0 && (
          <div className="alert alert-danger" role="alert">
            <Icon name="alert" size={18} />
            {error.isOffline ? 'يحتاج اتصالاً بالخادم.' : error.message}
          </div>
        )}
      </div>
    </Modal>
  );
}

/** دفعة لمورد: تُسدَّد بها أقدم فواتير الشراء غير المدفوعة. */
export function SupplierPaymentDialog({ supplier, onClose, onDone }: { supplier: Supplier; onClose: () => void; onDone: () => void }) {
  const { api } = useSession();
  const methods = useLiveQuery(async () => (await db.payment_methods.toArray()).filter((m) => m.is_active).sort((a, b) => a.sort_order - b.sort_order), [], []);
  const balance = parse(supplier.balance);
  const [amountText, setAmountText] = useState(balance.gt(ZERO) ? toApi(balance) : '');
  const [methodId, setMethodId] = useState<number | null>(null);
  const [reference, setReference] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);

  const parsed = tryParse(amountText);
  const amount = parsed && parsed.gt(ZERO) && parsed.decimalPlaces() <= 2 ? parsed : null;
  const method = methods.find((m) => m.id === methodId) ?? methods.find((m) => m.code === 'cash') ?? methods[0];

  async function submit() {
    if (!amount || !method) return;
    setBusy(true);
    setError(null);
    try {
      await api.post('/supplier-payments', {
        uuid: uuid(),
        supplier_id: supplier.id,
        payment_method_id: method.id,
        amount: toApi(amount),
        reference: reference.trim() || null,
      });
      onDone();
    } catch (e) {
      setError(e instanceof ApiError ? (e.isOffline ? 'الدفع للموردين يحتاج اتصالاً بالخادم.' : (e.field('amount') ?? e.message)) : 'تعذر تسجيل الدفعة.');
    } finally {
      setBusy(false);
    }
  }

  return (
    <Modal
      title={`دفعة إلى ${supplier.name}`}
      onClose={onClose}
      footer={
        <button type="button" className="btn btn-primary btn-lg btn-block" disabled={busy || !amount || !method} onClick={() => void submit()}>
          {busy ? <span className="spinner" /> : <>تسجيل الدفعة{amount && <>{' · '}<span className="num">{formatMoney(amount)}</span></>}</>}
        </button>
      }
    >
      <div className="form-stack">
        <div className="balance-strip">
          <span>المستحق له</span>
          <strong className={`num ${balance.gt(ZERO) ? 'debt' : ''}`}>{formatMoney(balance)}</strong>
        </div>
        <div className="field">
          <label htmlFor="sp-amount">المبلغ</label>
          <input id="sp-amount" className="input plain num big-input" dir="ltr" inputMode="decimal" value={amountText} onChange={(e) => setAmountText(e.target.value)} onFocus={(e) => e.target.select()} autoFocus />
        </div>
        {methods.length > 1 && (
          <fieldset className="radio-cards inline">
            <legend>من أين؟</legend>
            {methods.map((m) => (
              <label key={m.id} className={method?.id === m.id ? 'on' : ''}>
                <input type="radio" name="sp-method" checked={method?.id === m.id} onChange={() => setMethodId(m.id)} />
                <strong>{m.name_ar}</strong>
              </label>
            ))}
          </fieldset>
        )}
        <div className="field">
          <label htmlFor="sp-ref">مرجع (اختياري)</label>
          <input id="sp-ref" className="input plain" value={reference} onChange={(e) => setReference(e.target.value)} placeholder="رقم الحوالة أو الشيك" />
        </div>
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

function Field({ label, error, children }: { label: string; error?: string; children: ReactNode }) {
  return (
    <div className="field">
      <label>{label}</label>
      {children}
      {error && <span className="field-error">{error}</span>}
    </div>
  );
}
