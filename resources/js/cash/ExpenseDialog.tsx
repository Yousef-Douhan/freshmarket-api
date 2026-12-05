import { useState } from 'react';
import { useLiveQuery } from 'dexie-react-hooks';
import { useSession } from '../auth/AuthContext';
import { db } from '../db/db';
import { Icon } from '../components/Icon';
import { Modal } from '../components/Modal';
import { ApiError } from '../lib/api';
import { formatMoney, toApi, tryParse, ZERO } from '../lib/money';
import { uuid } from '../lib/uuid';

/**
 * مصروف جديد (القسم 7.7) مع صورة الإيصال اختيارياً. الفئات وطرق الدفع من بيانات المتصفح.
 * دون اتصال: يُحفظ في الصندوق الصادر بلا صورة ويُرفع لاحقاً.
 */
export function ExpenseDialog({ onClose, onDone }: { onClose: () => void; onDone: (offline: boolean) => void }) {
  const { api } = useSession();
  const categories = useLiveQuery(async () => (await db.expense_categories.toArray()).filter((c) => c.is_active).sort((a, b) => a.sort_order - b.sort_order), [], []);
  const methods = useLiveQuery(async () => (await db.payment_methods.toArray()).filter((m) => m.is_active).sort((a, b) => a.sort_order - b.sort_order), [], []);
  const [categoryId, setCategoryId] = useState<number | null>(null);
  const [methodId, setMethodId] = useState<number | null>(null);
  const [amountText, setAmountText] = useState('');
  const [description, setDescription] = useState('');
  const [image, setImage] = useState<File | null>(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<ApiError | null>(null);

  const parsed = tryParse(amountText);
  const amount = parsed && parsed.gt(ZERO) && parsed.decimalPlaces() <= 2 ? parsed : null;
  const method = methods.find((m) => m.id === methodId) ?? methods.find((m) => m.code === 'cash') ?? methods[0];

  async function submit() {
    if (!amount || !categoryId || !method) return;
    setBusy(true);
    setError(null);
    const id = uuid();
    const fields: Record<string, string> = {
      uuid: id,
      expense_category_id: String(categoryId),
      amount: toApi(amount),
      payment_method_id: String(method.id),
      expense_date: new Date().toLocaleDateString('en-CA'),
    };
    if (description.trim()) fields.description = description.trim();
    try {
      const form = new FormData();
      for (const [k, v] of Object.entries(fields)) form.append(k, v);
      if (image) form.append('receipt_image', image);
      await api.postForm('/expenses', form);
      onDone(false);
    } catch (e) {
      if (e instanceof ApiError && e.isOffline) {
        const now = new Date().toISOString();
        const category = categories.find((c) => c.id === categoryId);
        await db.outbox.add({
          operation_uuid: uuid(),
          entity: 'expense',
          action: 'create',
          entity_uuid: id,
          payload: { ...fields, expense_category_id: categoryId, payment_method_id: method.id },
          status: 'pending',
          attempts: 0,
          last_error: null,
          server_id: null,
          summary: { total: toApi(amount), customer: category?.name_ar ?? null },
          created_at: now,
          updated_at: now,
        });
        onDone(true);
      } else {
        setError(e instanceof ApiError ? e : new ApiError('تعذر تسجيل المصروف.'));
      }
    } finally {
      setBusy(false);
    }
  }

  return (
    <Modal
      title="مصروف جديد"
      onClose={onClose}
      footer={
        <button type="button" className="btn btn-primary btn-lg btn-block" disabled={busy || !amount || !categoryId || !method} onClick={() => void submit()}>
          {busy ? <span className="spinner" /> : <>تسجيل المصروف{amount && <>{' · '}<span className="num">{formatMoney(amount)}</span></>}</>}
        </button>
      }
    >
      <div className="form-stack">
        <fieldset className="chip-picker">
          <legend>الفئة</legend>
          {categories.map((c) => (
            <button key={c.id} type="button" className={categoryId === c.id ? 'on' : ''} aria-pressed={categoryId === c.id} onClick={() => setCategoryId(c.id)}>
              {c.name_ar}
            </button>
          ))}
          {categories.length === 0 && <p className="muted small">لا توجد فئات. زامن البيانات أولاً.</p>}
        </fieldset>
        {error?.field('expense_category_id') && <span className="field-error">{error.field('expense_category_id')}</span>}

        <div className="field">
          <label htmlFor="exp-amount">المبلغ</label>
          <input id="exp-amount" className="input plain num big-input" dir="ltr" inputMode="decimal" placeholder="0.00" value={amountText} onChange={(e) => setAmountText(e.target.value)} />
          {error?.field('amount') && <span className="field-error">{error.field('amount')}</span>}
        </div>

        {methods.length > 1 && (
          <fieldset className="radio-cards inline">
            <legend>من أين دُفع؟</legend>
            {methods.map((m) => (
              <label key={m.id} className={method?.id === m.id ? 'on' : ''}>
                <input type="radio" name="exp-method" checked={method?.id === m.id} onChange={() => setMethodId(m.id)} />
                <strong>{m.name_ar}</strong>
              </label>
            ))}
          </fieldset>
        )}

        <div className="field">
          <label htmlFor="exp-desc">الوصف (اختياري)</label>
          <input id="exp-desc" className="input plain" value={description} onChange={(e) => setDescription(e.target.value)} placeholder="مثلاً: أكياس نايلون" />
        </div>

        <label className="file-drop">
          <input type="file" accept="image/jpeg,image/png,image/webp" capture="environment" onChange={(e) => setImage(e.target.files?.[0] ?? null)} />
          <Icon name="receipt" size={20} />
          <span>{image ? image.name : 'صورة الإيصال (اختياري)'}</span>
          {image && <small className="muted num">{Math.round(image.size / 1024)} KB</small>}
        </label>
        {error?.field('receipt_image') && <span className="field-error">{error.field('receipt_image')}</span>}

        {error && Object.keys(error.fieldErrors).length === 0 && (
          <div className="alert alert-danger" role="alert">
            <Icon name="alert" size={18} />
            {error.message}
          </div>
        )}
      </div>
    </Modal>
  );
}
