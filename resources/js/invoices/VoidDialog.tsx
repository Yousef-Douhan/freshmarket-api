import { useState } from 'react';
import { useSession } from '../auth/AuthContext';
import { Icon } from '../components/Icon';
import { Modal } from '../components/Modal';
import { ApiError } from '../lib/api';
import { formatMoney, parse, ZERO } from '../lib/money';
import type { Sale } from './types';

/**
 * إلغاء فاتورة (القسم 7.4): يعيد المخزون، ويلغي الدين، والمبلغ المدفوع إما يُرد نقداً
 * أو يبقى رصيداً للعميل. يحتاج اتصالاً بالخادم.
 */
export function VoidDialog({ sale, onClose, onDone }: { sale: Sale; onClose: () => void; onDone: () => void }) {
  const { api } = useSession();
  const [reason, setReason] = useState('');
  const [refund, setRefund] = useState<'cash' | 'account'>('cash');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<ApiError | null>(null);
  const paid = parse(sale.paid_amount);

  async function submit() {
    setBusy(true);
    setError(null);
    try {
      await api.post(`/sales/${sale.id}/void`, { reason: reason.trim(), refund_method: refund });
      onDone();
    } catch (e) {
      setError(e instanceof ApiError ? e : new ApiError('تعذر إلغاء الفاتورة.'));
    } finally {
      setBusy(false);
    }
  }

  return (
    <Modal
      title="إلغاء الفاتورة"
      onClose={onClose}
      footer={
        <button type="button" className="btn btn-lg btn-block btn-danger" disabled={busy || reason.trim().length < 3} onClick={() => void submit()}>
          {busy ? <span className="spinner" /> : 'تأكيد الإلغاء'}
        </button>
      }
    >
      <div className="form-stack">
        <div className="alert alert-warning">
          <Icon name="alert" size={20} />
          <span>
            سيعود المخزون، ويُلغى الدين المتبقي. الإلغاء نهائي ولا يمكن التراجع عنه.
          </span>
        </div>

        <div className="field">
          <label htmlFor="void-reason">سبب الإلغاء</label>
          <textarea id="void-reason" className="input textarea" rows={3} value={reason} onChange={(e) => setReason(e.target.value)} autoFocus />
          {error?.field('reason') && <span className="field-error">{error.field('reason')}</span>}
        </div>

        {paid.gt(ZERO) && (
          <fieldset className="radio-cards">
            <legend>
              المبلغ المدفوع <span className="num">{formatMoney(paid)}</span>
            </legend>
            <label className={refund === 'cash' ? 'on' : ''}>
              <input type="radio" name="refund" checked={refund === 'cash'} onChange={() => setRefund('cash')} />
              <strong>يُرد نقداً للعميل</strong>
              <small>يخرج المبلغ من الصندوق.</small>
            </label>
            <label className={`${refund === 'account' ? 'on' : ''}${sale.customer.is_walk_in ? ' disabled' : ''}`}>
              <input type="radio" name="refund" checked={refund === 'account'} disabled={sale.customer.is_walk_in} onChange={() => setRefund('account')} />
              <strong>يبقى رصيداً للعميل</strong>
              <small>{sale.customer.is_walk_in ? 'غير متاح للعميل النقدي.' : 'يُخصم من مشترياته القادمة.'}</small>
            </label>
          </fieldset>
        )}

        {error && !error.field('reason') && (
          <div className="alert alert-danger" role="alert">
            <Icon name="alert" size={18} />
            {error.isOffline ? 'الإلغاء يحتاج اتصالاً بالخادم.' : error.message}
          </div>
        )}
      </div>
    </Modal>
  );
}
