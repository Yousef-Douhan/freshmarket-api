import { useEffect, useState } from 'react';
import { useSession } from '../auth/AuthContext';
import { Icon } from '../components/Icon';
import { Modal } from '../components/Modal';
import { UNIT_SHORT } from '../invoices/types';
import { ApiError } from '../lib/api';
import { dateTime } from '../lib/dates';
import { formatMoney, formatQty, parse, toApi, tryParse, ZERO } from '../lib/money';
import { MOVEMENT_LABEL, WASTAGE_REASONS, type Movement, type StockRow } from './types';

const unitOf = (row: StockRow) => UNIT_SHORT[row.unit_code] ?? row.unit_code;

/** تسجيل هدر (القسم 7.9): الكمية بالوحدة الأساسية، وتخرج من المخزون بمتوسط التكلفة. */
export function WastageDialog({ row, onClose, onDone }: { row: StockRow; onClose: () => void; onDone: () => void }) {
  const { api } = useSession();
  const [qty, setQty] = useState('');
  const [reason, setReason] = useState('spoiled');
  const [notes, setNotes] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<ApiError | null>(null);
  const value = tryParse(qty);
  const valid = value !== null && value.gt(ZERO) && value.decimalPlaces() <= 3;
  const over = valid && value!.gt(parse(row.quantity));

  async function submit() {
    if (!value || !valid) return;
    setBusy(true);
    setError(null);
    try {
      await api.post('/stock/wastage', { product_id: row.product_id, quantity: toApi(value, 3), reason, notes: notes.trim() || null });
      onDone();
    } catch (e) {
      setError(e instanceof ApiError ? e : new ApiError('تعذر تسجيل الهدر.'));
    } finally {
      setBusy(false);
    }
  }

  return (
    <Modal
      title={`هدر: ${row.name_ar}`}
      onClose={onClose}
      footer={
        <button type="button" className="btn btn-danger btn-lg btn-block" disabled={busy || !valid} onClick={() => void submit()}>
          {busy ? <span className="spinner" /> : 'تسجيل الهدر'}
        </button>
      }
    >
      <div className="form-stack">
        <div className="balance-strip">
          <span>الموجود حالياً</span>
          <strong className="num">
            {formatQty(row.quantity)} {unitOf(row)}
          </strong>
        </div>
        <div className="field">
          <label htmlFor="w-qty">الكمية التالفة ({unitOf(row)})</label>
          <input id="w-qty" className="input plain num big-input" dir="ltr" inputMode="decimal" value={qty} onChange={(e) => setQty(e.target.value)} autoFocus />
          {over && <small className="field-error">أكبر من الموجود؛ سيصبح المخزون سالباً.</small>}
          {error?.field('quantity') && <span className="field-error">{error.field('quantity')}</span>}
        </div>
        <fieldset className="chip-picker">
          <legend>السبب</legend>
          {WASTAGE_REASONS.map(([key, label]) => (
            <button key={key} type="button" className={reason === key ? 'on' : ''} aria-pressed={reason === key} onClick={() => setReason(key)}>
              {label}
            </button>
          ))}
        </fieldset>
        <div className="field">
          <label htmlFor="w-notes">ملاحظة (اختياري)</label>
          <input id="w-notes" className="input plain" value={notes} onChange={(e) => setNotes(e.target.value)} />
        </div>
        {error && !error.field('quantity') && (
          <div className="alert alert-danger" role="alert">
            <Icon name="alert" size={18} />
            {error.isOffline ? 'تسجيل الهدر يحتاج اتصالاً بالخادم.' : error.message}
          </div>
        )}
      </div>
    </Modal>
  );
}

/** تسوية يدوية: تكتب الكمية الصحيحة الآن، ويسجّل الخادم الفرق فقط كحركة تسوية. */
export function AdjustDialog({ row, onClose, onDone }: { row: StockRow; onClose: () => void; onDone: (message: string) => void }) {
  const { api } = useSession();
  const [qty, setQty] = useState('');
  const [reason, setReason] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<ApiError | null>(null);
  const value = tryParse(qty);
  const valid = value !== null && !value.isNegative() && value.decimalPlaces() <= 3;
  const diff = valid ? value!.sub(parse(row.quantity)) : null;

  async function submit() {
    if (!value || !valid) return;
    setBusy(true);
    setError(null);
    try {
      const res = await api.post<{ message?: string }>('/stock/adjustments', { product_id: row.product_id, quantity: toApi(value, 3), reason: reason.trim() });
      onDone(res.message ?? 'تمت التسوية.');
    } catch (e) {
      setError(e instanceof ApiError ? e : new ApiError('تعذرت التسوية.'));
    } finally {
      setBusy(false);
    }
  }

  return (
    <Modal
      title={`تسوية: ${row.name_ar}`}
      onClose={onClose}
      footer={
        <button type="button" className="btn btn-primary btn-lg btn-block" disabled={busy || !valid || reason.trim().length < 3} onClick={() => void submit()}>
          {busy ? <span className="spinner" /> : 'حفظ التسوية'}
        </button>
      }
    >
      <div className="form-stack">
        <div className="balance-strip">
          <span>الكمية في النظام</span>
          <strong className="num">
            {formatQty(row.quantity)} {unitOf(row)}
          </strong>
        </div>
        <div className="field">
          <label htmlFor="a-qty">الكمية الصحيحة الآن ({unitOf(row)})</label>
          <input id="a-qty" className="input plain num big-input" dir="ltr" inputMode="decimal" value={qty} onChange={(e) => setQty(e.target.value)} autoFocus />
        </div>
        {diff && !diff.isZero() && (
          <div className={`summary-row ${diff.gt(ZERO) ? 'ok' : 'warn'}`}>
            <span>{diff.gt(ZERO) ? 'زيادة تُضاف' : 'نقص يُخصم'}</span>
            <strong className="num">
              {formatQty(diff.abs())} {unitOf(row)}
            </strong>
          </div>
        )}
        <div className="field">
          <label htmlFor="a-reason">السبب</label>
          <input id="a-reason" className="input plain" value={reason} onChange={(e) => setReason(e.target.value)} placeholder="مثلاً: خطأ في إدخال كمية الشراء" />
        </div>
        {error && (
          <div className="alert alert-danger" role="alert">
            <Icon name="alert" size={18} />
            {error.isOffline ? 'التسوية تحتاج اتصالاً بالخادم.' : error.message}
          </div>
        )}
      </div>
    </Modal>
  );
}

/** حركات المنتج: كل دخول وخروج والرصيد بعده (القسم 6.4). */
export function MovementsDialog({ row, showCost, onClose }: { row: StockRow; showCost: boolean; onClose: () => void }) {
  const { api } = useSession();
  const [items, setItems] = useState<Movement[] | null>(null);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    api
      .get<{ data: Movement[] }>(`/stock/${row.product_id}/movements`)
      .then((b) => setItems(b.data))
      .catch((e) => setError(e instanceof ApiError ? e.message : 'تعذر التحميل.'));
  }, [api, row.product_id]);

  return (
    <Modal title={`حركات ${row.name_ar}`} onClose={onClose} width={560}>
      {error && <p className="field-error">{error}</p>}
      {!items && !error && (
        <div className="center-pad">
          <span className="spinner" />
        </div>
      )}
      {items?.map((m) => {
        const q = parse(m.quantity);
        return (
          <div className="list-row" key={m.id}>
            <span className={`lead ${q.isNegative() ? 'out' : 'in'}`}>
              <Icon name={q.isNegative() ? 'trendDown' : 'trendUp'} size={18} />
            </span>
            <div className="grow">
              <div className="title">{MOVEMENT_LABEL[m.movement_type] ?? m.movement_type}</div>
              <div className="sub">
                {dateTime(new Date(m.moved_at))}
                {m.reason ? ` · ${m.reason}` : ''}
                {showCost && m.unit_cost ? ` · تكلفة ${formatMoney(m.unit_cost)}` : ''}
              </div>
            </div>
            <span className="move-qty">
              <strong className={`num ${q.isNegative() ? 'debt' : 'credit'}`}>
                {q.isNegative() ? '−' : '+'}
                {formatQty(q.abs())}
              </strong>
              <small className="muted num">الرصيد {formatQty(m.qty_after)}</small>
            </span>
          </div>
        );
      })}
      {items?.length === 0 && <p className="muted">لا حركات.</p>}
    </Modal>
  );
}
