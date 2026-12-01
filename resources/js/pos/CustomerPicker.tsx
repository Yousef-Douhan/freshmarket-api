import { useState } from 'react';
import type { Customer } from '../db/db';
import { Icon } from '../components/Icon';
import { Modal } from '../components/Modal';
import { formatMoney, westernDigits } from '../lib/money';
import { useCustomers } from './catalog';

/** اختيار عميل الفاتورة من العملاء المحفوظين في المتصفح، مع بحث بالاسم أو الهاتف. null = عميل نقدي. */
export function CustomerPicker({ onPick, onClose }: { onPick: (customer: Customer | null) => void; onClose: () => void }) {
  const customers = useCustomers();
  const [query, setQuery] = useState('');
  const q = westernDigits(query.trim().toLowerCase());
  const shown = customers.filter((c) => !q || c.name.toLowerCase().includes(q) || (c.phone ?? '').includes(q));

  return (
    <Modal title="اختر العميل" onClose={onClose}>
      <div className="input-wrap" style={{ marginBottom: 12 }}>
        <span className="input-icon">
          <Icon name="search" size={20} />
        </span>
        <input className="input" placeholder="ابحث بالاسم أو الهاتف" value={query} onChange={(e) => setQuery(e.target.value)} aria-label="بحث" autoFocus />
      </div>

      <div className="pick-list">
        <button type="button" className="pick" onClick={() => onPick(null)}>
          <span className="avatar soft">
            <Icon name="cart" size={18} />
          </span>
          <span className="grow">
            <strong>عميل نقدي</strong>
            <small className="muted">بيع نقدي بلا دين</small>
          </span>
        </button>
        {shown.map((c) => (
          <button type="button" key={c.id} className="pick" onClick={() => onPick(c)}>
            <span className="avatar">{Array.from(c.name)[0] ?? '؟'}</span>
            <span className="grow">
              <strong>{c.name}</strong>
              <small className="muted num">{c.phone ?? ''}</small>
            </span>
            <span className={`num ${Number(c.balance) > 0 ? 'debt' : 'muted'}`}>{formatMoney(c.balance)}</span>
          </button>
        ))}
        {shown.length === 0 && <p className="muted center-pad">لا يوجد عميل بهذا الاسم.</p>}
      </div>
    </Modal>
  );
}
