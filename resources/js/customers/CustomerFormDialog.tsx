import { useState, type ReactNode } from 'react';
import { useSession } from '../auth/AuthContext';
import { can } from '../auth/session';
import { Icon } from '../components/Icon';
import { Modal } from '../components/Modal';
import { ApiError } from '../lib/api';
import { tryParse, westernDigits } from '../lib/money';
import { uuid } from '../lib/uuid';
import type { CustomerRow } from './types';

/**
 * إضافة عميل أو تعديله. سقف الدين والرصيد الافتتاحي للمدير فقط (customers.manage)،
 * والكاشير يضيف الاسم والهاتف فقط. يحتاج اتصالاً بالخادم.
 */
export function CustomerFormDialog({ customer, onClose, onSaved }: { customer?: CustomerRow; onClose: () => void; onSaved: (c: CustomerRow) => void }) {
  const { api, session } = useSession();
  const manage = can(session.user, 'customers.manage');
  const [name, setName] = useState(customer?.name ?? '');
  const [phone, setPhone] = useState(customer?.phone ?? '');
  const [address, setAddress] = useState(customer?.address ?? '');
  const [notes, setNotes] = useState(customer?.notes ?? '');
  const [limit, setLimit] = useState(customer?.credit_limit ?? '');
  const [opening, setOpening] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<ApiError | null>(null);

  const limitBad = limit !== '' && !tryParse(limit);
  const openingBad = opening !== '' && !tryParse(opening);

  async function submit() {
    setBusy(true);
    setError(null);
    const body: Record<string, unknown> = {
      name: name.trim(),
      phone: westernDigits(phone).replace(/[\s-]/g, '') || null,
      address: address.trim() || null,
      notes: notes.trim() || null,
    };
    if (manage) body.credit_limit = limit === '' ? null : westernDigits(limit);
    if (manage && !customer && opening !== '') body.opening_balance = westernDigits(opening);
    try {
      const res = customer
        ? await api.put<{ data: CustomerRow }>(`/customers/${customer.id}`, body)
        : await api.post<{ data: CustomerRow }>('/customers', { uuid: uuid(), ...body });
      onSaved(res.data);
    } catch (e) {
      setError(e instanceof ApiError ? e : new ApiError('تعذر حفظ العميل.'));
    } finally {
      setBusy(false);
    }
  }

  return (
    <Modal
      title={customer ? 'تعديل العميل' : 'عميل جديد'}
      onClose={onClose}
      footer={
        <button type="button" className="btn btn-primary btn-lg btn-block" disabled={busy || !name.trim() || limitBad || openingBad} onClick={() => void submit()}>
          {busy ? <span className="spinner" /> : 'حفظ'}
        </button>
      }
    >
      <div className="form-stack">
        <Field label="الاسم" error={error?.field('name')}>
          <input id="c-name" className="input plain" value={name} onChange={(e) => setName(e.target.value)} autoFocus />
        </Field>
        <Field label="رقم الهاتف" error={error?.field('phone')}>
          <input id="c-phone" className="input plain num" dir="ltr" inputMode="tel" value={phone} onChange={(e) => setPhone(e.target.value)} placeholder="0599123456" />
        </Field>
        <Field label="العنوان" error={error?.field('address')}>
          <input id="c-address" className="input plain" value={address} onChange={(e) => setAddress(e.target.value)} />
        </Field>
        {manage && (
          <div className="two-cols">
            <Field label="سقف الدين (₪)" hint="فارغ = بلا سقف" error={error?.field('credit_limit') ?? (limitBad ? 'رقم غير صالح' : undefined)}>
              <input id="c-limit" className="input plain num" dir="ltr" inputMode="decimal" value={limit} onChange={(e) => setLimit(e.target.value)} />
            </Field>
            {!customer && (
              <Field label="رصيد افتتاحي (₪)" hint="دين سابق قبل النظام" error={error?.field('opening_balance') ?? (openingBad ? 'رقم غير صالح' : undefined)}>
                <input id="c-opening" className="input plain num" dir="ltr" inputMode="decimal" value={opening} onChange={(e) => setOpening(e.target.value)} />
              </Field>
            )}
          </div>
        )}
        <Field label="ملاحظات" error={error?.field('notes')}>
          <textarea id="c-notes" className="input textarea" rows={2} value={notes} onChange={(e) => setNotes(e.target.value)} />
        </Field>
        {error && Object.keys(error.fieldErrors).length === 0 && (
          <div className="alert alert-danger" role="alert">
            <Icon name="alert" size={18} />
            {error.isOffline ? 'إضافة العملاء وتعديلهم تحتاج اتصالاً بالخادم.' : error.message}
          </div>
        )}
      </div>
    </Modal>
  );
}

function Field({ label, hint, error, children }: { label: string; hint?: string; error?: string; children: ReactNode }) {
  return (
    <div className="field">
      <label>
        {label}
        {hint && <small className="muted"> · {hint}</small>}
      </label>
      {children}
      {error && <span className="field-error">{error}</span>}
    </div>
  );
}
