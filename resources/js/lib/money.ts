import Decimal from 'decimal.js';

/**
 * المبالغ والكميات بـ Decimal ولا تُحسب أبداً بأرقام JavaScript العشرية (0.1 + 0.2).
 * التقريب نصفي بعيداً عن الصفر، مثل brick/math (HALF_UP) على الخادم.
 */
export const D = Decimal.clone({ precision: 40, rounding: Decimal.ROUND_HALF_UP });
export type Dec = InstanceType<typeof D>;

export const ZERO = new D(0);

/** يقرأ مبلغاً كما يرسله الخادم ("12.50"). القيمة الفارغة = صفر. */
export function parse(value: string | number | null | undefined): Dec {
  if (value === null || value === undefined) return ZERO;
  const text = String(value).trim();
  return text === '' ? ZERO : new D(text);
}

/** إدخال المستخدم: قد يكون بأرقام عربية (٣٫٥) أو غير صالح، فيعيد null بدل الاستثناء. */
export function tryParse(value: string | null | undefined): Dec | null {
  const text = westernDigits(value ?? '').trim();
  if (text === '' || !/^-?\d*(\.\d*)?$/.test(text) || text === '.' || text === '-') return null;
  return new D(text);
}

export function round(value: Dec, scale = 2): Dec {
  return value.toDecimalPlaces(scale, D.ROUND_HALF_UP);
}

/** النص المرسل للخادم: منزلتان دائماً ("5" ← "5.00"). */
export function toApi(value: Dec, scale = 2): string {
  return round(value, scale).toFixed(scale);
}

/** للعرض: "1,234.50 ₪". الأرقام غربية دائماً. */
export function formatMoney(value: Dec | string | number, { scale = 2, currency = '₪' as string | null } = {}): string {
  const dec = typeof value === 'object' ? value : parse(value);
  const fixed = round(dec, scale).toFixed(scale);
  const negative = fixed.startsWith('-');
  const [whole, fraction] = (negative ? fixed.slice(1) : fixed).split('.');
  const grouped = whole.replace(/\B(?=(\d{3})+(?!\d))/g, ',');
  const number = `${negative ? '-' : ''}${grouped}${fraction ? `.${fraction}` : ''}`;
  return currency ? `${number} ${currency}` : number;
}

/** كمية للعرض بلا أصفار زائدة: "2.350" ← "2.35"، "3.000" ← "3". */
export function formatQty(value: Dec | string): string {
  const dec = typeof value === 'object' ? value : parse(value);
  return round(dec, 3).toFixed(3).replace(/\.?0+$/, '');
}

export function westernDigits(input: string): string {
  return input.replace(/[٠-٩]/g, (d) => String('٠١٢٣٤٥٦٧٨٩'.indexOf(d))).replace(/[٫,]/g, '.');
}
