import { dateTime } from '../lib/dates';
import { formatMoney, formatQty, parse, ZERO } from '../lib/money';
import { UNIT_SHORT, type Sale } from './types';

/**
 * إيصال الطباعة (طابعة حرارية 80 مم أو A4). مخفي على الشاشة، ويظهر وحده عند window.print().
 */
export function Receipt({ sale, branch }: { sale: Sale; branch: string | null }) {
  return (
    <div className="receipt" aria-hidden="true">
      <div className="r-head">
        <strong>FreshMarket</strong>
        <span>{branch ?? 'محل الخضار والفواكه'}</span>
      </div>
      <div className="r-meta">
        <span>فاتورة</span>
        <span className="num">{sale.invoice_no}</span>
      </div>
      <div className="r-meta">
        <span>{dateTime(new Date(sale.sold_at))}</span>
        <span>{sale.cashier?.name}</span>
      </div>
      {sale.customer.name && <div className="r-meta">العميل: {sale.customer.name}</div>}
      {sale.status === 'voided' && <div className="r-void">ملغاة</div>}
      <table>
        <tbody>
          {(sale.items ?? []).map((i) => (
            <tr key={i.id}>
              <td>
                {i.product_name_ar}
                <br />
                <span className="num">
                  {formatQty(i.quantity)} {UNIT_SHORT[i.unit_code] ?? i.unit_code} × {formatMoney(i.unit_price, { currency: null })}
                </span>
              </td>
              <td className="num end">{formatMoney(i.line_total, { currency: null })}</td>
            </tr>
          ))}
        </tbody>
      </table>
      <div className="r-total">
        <span>الإجمالي</span>
        <span className="num">{formatMoney(sale.total)}</span>
      </div>
      <div className="r-meta">
        <span>المدفوع</span>
        <span className="num">{formatMoney(sale.paid_amount)}</span>
      </div>
      {parse(sale.balance_due).gt(ZERO) && (
        <div className="r-meta">
          <span>المتبقي ديناً</span>
          <span className="num">{formatMoney(sale.balance_due)}</span>
        </div>
      )}
      <div className="r-foot">شكراً لزيارتكم</div>
    </div>
  );
}
