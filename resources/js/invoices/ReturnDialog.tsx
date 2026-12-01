import { useMemo, useState } from 'react';
import { useSession } from '../auth/AuthContext';
import { Icon } from '../components/Icon';
import { Modal } from '../components/Modal';
import { ApiError } from '../lib/api';
import { formatMoney, formatQty, parse, round, toApi, tryParse, ZERO } from '../lib/money';
import { uuid } from '../lib/uuid';
import { UNIT_SHORT, type Sale } from './types';

interface Row {
  quantity: string;
  condition: 'resellable' | 'damaged';
}

/**
 * مرتجع مبيعات (القسم 7.5): كمية لكل بند حتى ما بيع منه ولم يُرجع، وحالة البضاعة
 * (سليمة تعود للمخزون، أو تالفة تُسجّل هدراً). القيمة تقريبية هنا والخادم يحسبها بدقة بعد خصم الفاتورة.
 */
export function ReturnDialog({ sale, onClose, onDone }: { sale: Sale; onClose: () => void; onDone: () => void }) {
  const { api } = useSession();
  const items = (sale.items ?? []).filter((i) => parse(i.quantity).gt(parse(i.returned_quantity)));
  const [rows, setRows] = useState<Record<number, Row>>({});
  const [reason, setReason] = useState('');
  const [refund, setRefund] = useState<'cash' | 'account'>(sale.customer.is_walk_in ? 'cash' : 'account');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<ApiError | null>(null);

  const selected = useMemo(
    () =>
      items
        .map((item) => {
          const row = rows[item.id];
          const qty = row ? tryParse(row.quantity) : null;
          const max = parse(item.quantity).sub(parse(item.returned_quantity));
          return { item, row, qty, max, valid: qty !== null && qty.gt(ZERO) && qty.lte(max) };
        })
        .filter((x) => x.row && x.row.quantity !== ''),
    [items, rows],
  );
  const invalid = selected.some((x) => !x.valid);
  const estimate = selected.reduce((s, x) => (x.valid ? s.add(round(x.qty!.mul(parse(x.item.unit_price)))) : s), ZERO);

  function setRow(id: number, patch: Partial<Row>) {
    const empty: Row = { quantity: '', condition: 'resellable' };
    setRows((r) => ({ ...r, [id]: { ...(r[id] ?? empty), ...patch } }));
  }

  async function submit() {
    setBusy(true);
    setError(null);
    try {
      await api.post(`/sales/${sale.id}/returns`, {
        uuid: uuid(),
        reason: reason.trim(),
        refund_method: refund,
        items: selected.map((x) => ({ sale_item_id: x.item.id, quantity: toApi(x.qty!, 3), condition: x.row!.condition })),
      });
      onDone();
    } catch (e) {
      setError(e instanceof ApiError ? e : new ApiError('تعذر تسجيل المرتجع.'));
    } finally {
      setBusy(false);
    }
  }

  return (
    <Modal
      title="مرتجع مبيعات"
      onClose={onClose}
      width={620}
      footer={
        <button
          type="button"
          className="btn btn-primary btn-lg btn-block"
          disabled={busy || selected.length === 0 || invalid || reason.trim().length < 3}
          onClick={() => void submit()}
        >
          {busy ? <span className="spinner" /> : <>تسجيل المرتجع · <span className="num">≈ {formatMoney(estimate)}</span></>}
        </button>
      }
    >
      <div className="form-stack">
        <div className="return-items">
          {items.map((item) => {
            const max = parse(item.quantity).sub(parse(item.returned_quantity));
            const row = rows[item.id];
            const qty = row ? tryParse(row.quantity) : null;
            const bad = row?.quantity && (!qty || qty.lte(ZERO) || qty.gt(max));
            return (
              <div key={item.id} className={`return-item${row?.quantity ? ' on' : ''}`}>
                <div className="grow">
                  <strong>{item.product_name_ar}</strong>
                  <small className="muted">
                    متاح للإرجاع <span className="num">{formatQty(max)}</span> {UNIT_SHORT[item.unit_code] ?? item.unit_code} ·{' '}
                    <span className="num">{formatMoney(item.unit_price)}</span>
                  </small>
                </div>
                <input
                  className="input num qty-input"
                  inputMode="decimal"
                  placeholder="0"
                  value={row?.quantity ?? ''}
                  onChange={(e) => setRow(item.id, { quantity: e.target.value })}
                  aria-label={`كمية مرتجع ${item.product_name_ar}`}
                  aria-invalid={!!bad}
                />
                <button type="button" className="btn btn-ghost small-btn" onClick={() => setRow(item.id, { quantity: formatQty(max) })}>
                  الكل
                </button>
                {row?.quantity && (
                  <select
                    className="input select"
                    value={row.condition}
                    onChange={(e) => setRow(item.id, { condition: e.target.value as Row['condition'] })}
                    aria-label="حالة البضاعة"
                  >
                    <option value="resellable">سليمة: تعود للمخزون</option>
                    <option value="damaged">تالفة: هدر</option>
                  </select>
                )}
              </div>
            );
          })}
        </div>

        <div className="field">
          <label htmlFor="return-reason">سبب المرتجع</label>
          <input id="return-reason" className="input" value={reason} onChange={(e) => setReason(e.target.value)} placeholder="مثلاً: بضاعة غير طازجة" />
        </div>

        <fieldset className="radio-cards">
          <legend>قيمة المرتجع</legend>
          <label className={refund === 'cash' ? 'on' : ''}>
            <input type="radio" name="refund" checked={refund === 'cash'} onChange={() => setRefund('cash')} />
            <strong>تُرد نقداً</strong>
            <small>من الصندوق، بعد خصم أي دين على الفاتورة.</small>
          </label>
          <label className={`${refund === 'account' ? 'on' : ''}${sale.customer.is_walk_in ? ' disabled' : ''}`}>
            <input type="radio" name="refund" checked={refund === 'account'} disabled={sale.customer.is_walk_in} onChange={() => setRefund('account')} />
            <strong>تُخصم من حساب العميل</strong>
            <small>{sale.customer.is_walk_in ? 'غير متاح للعميل النقدي.' : 'تنقص دينه أو تبقى رصيداً له.'}</small>
          </label>
        </fieldset>

        {error && (
          <div className="alert alert-danger" role="alert">
            <Icon name="alert" size={18} />
            {error.isOffline ? 'المرتجع يحتاج اتصالاً بالخادم.' : error.message}
          </div>
        )}
      </div>
    </Modal>
  );
}
