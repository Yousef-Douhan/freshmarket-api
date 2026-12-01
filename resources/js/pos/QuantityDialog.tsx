import { useEffect, useState } from 'react';
import { Modal } from '../components/Modal';
import { Icon } from '../components/Icon';
import { illustrationUrl, tintFor } from '../lib/illustrations';
import { formatMoney, formatQty, parse, round, tryParse, westernDigits, ZERO } from '../lib/money';
import { useCart, type CartLine } from './cart';
import { unitShort, unitsFor, type UnitOption } from './catalog';

/**
 * نافذة الكمية/الوزن: لوحة أرقام كبيرة للمس، والكتابة من لوحة المفاتيح تعمل أيضاً على الكمبيوتر.
 * editing = تعديل بند موجود في السلة.
 */
export function QuantityDialog({
  productId,
  productName,
  editing,
  onClose,
}: {
  productId: number;
  productName: string;
  editing?: CartLine;
  onClose: () => void;
}) {
  const cart = useCart();
  const [options, setOptions] = useState<UnitOption[] | null>(null);
  const [selected, setSelected] = useState<UnitOption | null>(null);
  const [input, setInput] = useState(editing ? formatQty(editing.quantity) : '');
  const [replaceOnType, setReplaceOnType] = useState(true);

  useEffect(() => {
    void unitsFor(productId).then((list) => {
      setOptions(list);
      setSelected(list.find((o) => o.productUnit.id === editing?.productUnit.id) ?? list[0] ?? null);
    });
  }, [productId, editing?.productUnit.id]);

  const fraction = selected?.unit.allows_fraction ?? true;
  const maxDecimals = fraction ? 3 : 0;
  const qty = tryParse(input);
  const validQty = qty && qty.gt(ZERO) && (fraction || qty.isInteger()) ? qty : null;
  const price = selected ? parse(selected.productUnit.sale_price) : ZERO;

  function press(key: string) {
    setInput((current) => {
      let text = replaceOnType ? '' : current;
      if (key === 'back') return text.slice(0, -1);
      if (key === '.') {
        if (maxDecimals === 0 || text.includes('.')) return text;
        return text === '' ? '0.' : `${text}.`;
      }
      const dot = text.indexOf('.');
      if (dot !== -1 && text.length - dot - 1 >= maxDecimals) return text;
      if (dot === -1 && text.replace(/^0+/, '').length >= 6) return text;
      text = text === '0' ? key : text + key;
      return text;
    });
    setReplaceOnType(false);
  }

  function selectUnit(o: UnitOption) {
    setSelected(o);
    if (!o.unit.allows_fraction && input.includes('.')) setInput(input.split('.')[0]);
  }

  function confirm() {
    if (!validQty || !selected) return;
    const line = { productId, productName, productUnit: selected.productUnit, unit: selected.unit, quantity: validQty };
    if (editing) cart.replace(editing.id, line);
    else cart.add(line);
    onClose();
  }

  const quick = fraction ? ['0.25', '0.5', '1', '2', '3'] : ['1', '2', '3', '5', '10'];

  return (
    <Modal
      title={
        <span className="qty-title">
          <span className="qty-art" style={{ background: tintFor(productName) }}>
            <img src={illustrationUrl(productName)} alt="" />
          </span>
          {productName}
        </span>
      }
      onClose={onClose}
      footer={
        <button type="button" className="btn btn-accent btn-lg btn-block" disabled={!validQty} onClick={confirm}>
          {editing ? 'تحديث البند' : 'إضافة للسلة'}
          {validQty && <span className="num">· {formatMoney(round(validQty.mul(price)))}</span>}
        </button>
      }
    >
      {!options ? (
        <div className="center-pad">
          <span className="spinner" />
        </div>
      ) : options.length === 0 ? (
        <p className="muted">لا توجد وحدة بيع لهذا المنتج.</p>
      ) : (
        <div className="qty">
          {options.length > 1 && (
            <div className="segmented" role="radiogroup" aria-label="الوحدة">
              {options.map((o) => (
                <button
                  key={o.productUnit.id}
                  type="button"
                  role="radio"
                  aria-checked={o.productUnit.id === selected?.productUnit.id}
                  className={o.productUnit.id === selected?.productUnit.id ? 'on' : ''}
                  onClick={() => selectUnit(o)}
                >
                  {unitShort(o.unit)}
                  <small className="num">{formatMoney(o.productUnit.sale_price)}</small>
                </button>
              ))}
            </div>
          )}

          <label className="qty-display">
            <span className="muted">{selected?.unit.name_ar}</span>
            <input
              className={`num${replaceOnType ? ' dim' : ''}`}
              inputMode="decimal"
              autoFocus
              value={input}
              placeholder="0"
              aria-label="الكمية"
              onChange={(e) => {
                setInput(westernDigits(e.target.value).replace(/[^\d.]/g, ''));
                setReplaceOnType(false);
              }}
              onKeyDown={(e) => {
                if (e.key === 'Enter') confirm();
              }}
              onFocus={(e) => e.target.select()}
            />
          </label>

          <div className="qty-meta">
            <span className="muted num">
              {formatMoney(price)} / {selected ? unitShort(selected.unit) : ''}
            </span>
            {!fraction && qty && !qty.isInteger() && <span className="field-error">هذه الوحدة لا تقبل كسوراً</span>}
          </div>

          <div className="quick">
            {quick.map((q) => (
              <button
                key={q}
                type="button"
                className="btn btn-ghost"
                onClick={() => {
                  setInput(q);
                  setReplaceOnType(true);
                }}
              >
                <span className="num">{q}</span>
              </button>
            ))}
          </div>

          <div className="keypad" dir="ltr">
            {['7', '8', '9', '4', '5', '6', '1', '2', '3', '.', '0', 'back'].map((k) => (
              <button key={k} type="button" disabled={k === '.' && maxDecimals === 0} onClick={() => press(k)} aria-label={k === 'back' ? 'حذف' : k}>
                {k === 'back' ? <Icon name="arrowLeft" size={22} /> : k}
              </button>
            ))}
          </div>
        </div>
      )}
    </Modal>
  );
}
