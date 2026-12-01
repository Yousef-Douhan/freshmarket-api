import { useState } from 'react';
import { useSession } from '../auth/AuthContext';
import { Icon } from '../components/Icon';
import { Modal } from '../components/Modal';
import { ApiError } from '../lib/api';
import { formatMoney, parse, toApi, tryParse, ZERO } from '../lib/money';
import { uuid } from '../lib/uuid';
import type { Shift } from './types';

/** فتح وردية: النقد الموجود في الدرج الآن. إن اختلف عن إغلاق الوردية السابقة يُسجَّل الفرق تلقائياً. */
export function OpenShiftDialog({ onClose, onDone }: { onClose: () => void; onDone: (s: Shift) => void }) {
  const { api } = useSession();
  const [amount, setAmount] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<ApiError | null>(null);
  const value = tryParse(amount);
  const valid = value !== null && !value.isNegative() && value.decimalPlaces() <= 2;

  async function submit() {
    if (!value || !valid) return;
    setBusy(true);
    setError(null);
    try {
      const res = await api.post<{ data: Shift }>('/cash-shifts', { uuid: uuid(), opening_amount: toApi(value) });
      onDone(res.data);
    } catch (e) {
      setError(e instanceof ApiError ? e : new ApiError('تعذر فتح الوردية.'));
    } finally {
      setBusy(false);
    }
  }

  return (
    <Modal
      title="فتح وردية"
      onClose={onClose}
      footer={
        <button type="button" className="btn btn-primary btn-lg btn-block" disabled={busy || !valid} onClick={() => void submit()}>
          {busy ? <span className="spinner" /> : 'فتح الوردية'}
        </button>
      }
    >
      <div className="form-stack">
        <p className="muted" style={{ margin: 0 }}>
          عُدّ النقد الموجود في الدرج الآن واكتبه. هذا هو رصيد بداية الوردية.
        </p>
        <div className="field">
          <label htmlFor="open-amount">النقد في الدرج</label>
          <input id="open-amount" className="input plain num big-input" dir="ltr" inputMode="decimal" placeholder="0.00" value={amount} onChange={(e) => setAmount(e.target.value)} autoFocus />
          {error?.field('opening_amount') && <span className="field-error">{error.field('opening_amount')}</span>}
        </div>
        {error && !error.field('opening_amount') && (
          <div className="alert alert-danger" role="alert">
            <Icon name="alert" size={18} />
            {error.isOffline ? 'فتح الوردية يحتاج اتصالاً بالخادم.' : error.message}
          </div>
        )}
      </div>
    </Modal>
  );
}

/**
 * إغلاق الوردية (القسم 7.8): يعدّ الكاشير النقد، ويظهر الفرق عن المتوقع (زيادة أو عجز).
 * الفرق يُسجَّل حركة "فرق إغلاق" ولا يُخفى.
 */
export function CloseShiftDialog({ shift, onClose, onDone }: { shift: Shift; onClose: () => void; onDone: (s: Shift) => void }) {
  const { api } = useSession();
  const [counted, setCounted] = useState('');
  const [notes, setNotes] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<ApiError | null>(null);
  const expected = parse(shift.summary?.expected_amount);
  const value = tryParse(counted);
  const valid = value !== null && !value.isNegative() && value.decimalPlaces() <= 2;
  const diff = valid ? value!.sub(expected) : null;
  const needsNote = diff !== null && !diff.isZero();

  async function submit() {
    if (!value || !valid) return;
    setBusy(true);
    setError(null);
    try {
      const res = await api.post<{ data: Shift }>(`/cash-shifts/${shift.id}/close`, { counted_amount: toApi(value), notes: notes.trim() || null });
      onDone(res.data);
    } catch (e) {
      setError(e instanceof ApiError ? e : new ApiError('تعذر إغلاق الوردية.'));
    } finally {
      setBusy(false);
    }
  }

  return (
    <Modal
      title="إغلاق الوردية"
      onClose={onClose}
      footer={
        <button type="button" className="btn btn-primary btn-lg btn-block" disabled={busy || !valid || (needsNote && notes.trim().length < 3)} onClick={() => void submit()}>
          {busy ? <span className="spinner" /> : 'إغلاق الوردية'}
        </button>
      }
    >
      <div className="form-stack">
        <div className="balance-strip">
          <span>المتوقع في الدرج</span>
          <strong className="num">{formatMoney(expected)}</strong>
        </div>
        <div className="field">
          <label htmlFor="counted">النقد الفعلي بعد العدّ</label>
          <input id="counted" className="input plain num big-input" dir="ltr" inputMode="decimal" placeholder="0.00" value={counted} onChange={(e) => setCounted(e.target.value)} autoFocus />
          {error?.field('counted_amount') && <span className="field-error">{error.field('counted_amount')}</span>}
        </div>

        {diff !== null && (
          <div className={`summary-row ${diff.isZero() ? 'ok' : diff.gt(ZERO) ? 'ok' : 'warn'}`}>
            <span>{diff.isZero() ? 'مطابق تماماً' : diff.gt(ZERO) ? 'زيادة في الصندوق' : 'عجز في الصندوق'}</span>
            <strong className="num">{formatMoney(diff.abs())}</strong>
          </div>
        )}

        {needsNote && (
          <div className="field">
            <label htmlFor="close-notes">سبب الفرق</label>
            <input id="close-notes" className="input plain" value={notes} onChange={(e) => setNotes(e.target.value)} placeholder="مثلاً: باقٍ أُعطي خطأً لزبون" />
          </div>
        )}

        {error && !error.field('counted_amount') && (
          <div className="alert alert-danger" role="alert">
            <Icon name="alert" size={18} />
            {error.isOffline ? 'إغلاق الوردية يحتاج اتصالاً بالخادم.' : error.message}
          </div>
        )}
      </div>
    </Modal>
  );
}
