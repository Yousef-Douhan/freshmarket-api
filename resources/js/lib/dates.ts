// التواريخ بالعربية مع أرقام غربية (القسم 11.3)، مثل: "الثلاثاء 1 ديسمبر".
const fullFormat = new Intl.DateTimeFormat('ar-u-nu-latn', { weekday: 'long', day: 'numeric', month: 'long' });
const dateFormat = new Intl.DateTimeFormat('ar-u-nu-latn', { day: 'numeric', month: 'long', year: 'numeric' });
const dateTimeFormat = new Intl.DateTimeFormat('ar-u-nu-latn', { day: 'numeric', month: 'short', hour: 'numeric', minute: '2-digit' });
const dayFormat = new Intl.DateTimeFormat('ar-u-nu-latn', { weekday: 'short' });

export const fullDate = (d: Date) => fullFormat.format(d);
export const shortDate = (d: Date) => dateFormat.format(d);
/** "1 ديسمبر، 11:42 ص" */
export const dateTime = (d: Date) => dateTimeFormat.format(d);
export const weekday = (d: Date) => dayFormat.format(d);
export const greeting = (d: Date) => (d.getHours() < 12 ? 'صباح الخير' : 'مساء الخير');

/** "2026-12-01" ← تاريخ محلي (بدون انزياح المنطقة الزمنية). */
export function fromIsoDate(value: string): Date {
  const [y, m, d] = value.split('-').map(Number);
  return new Date(y, m - 1, d);
}
