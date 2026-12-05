import { useCallback, useEffect, useMemo, useState } from 'react';
import { Link, Navigate, useParams } from 'react-router';
import { useSession } from '../auth/AuthContext';
import { Icon } from '../components/Icon';
import { UNIT_SHORT } from '../invoices/types';
import { ApiError } from '../lib/api';
import { dateTime, fromIsoDate, shortDate } from '../lib/dates';
import { formatMoney, formatQty, parse } from '../lib/money';
import { canSee, reportByKey, type ColumnType, type Kpi, type ReportData, type Section } from '../reports/definitions';

type Preset = 'today' | 'yesterday' | 'week' | 'month' | 'last-month' | 'custom';
const PRESETS: [Preset, string][] = [
  ['today', 'اليوم'],
  ['yesterday', 'أمس'],
  ['week', 'آخر 7 أيام'],
  ['month', 'هذا الشهر'],
  ['last-month', 'الشهر الماضي'],
  ['custom', 'فترة أخرى'],
];

const MAX_DAYS = 366; // نفس حد ReportPeriod على الخادم

/** YYYY-MM-DD بالتوقيت المحلي */
const iso = (d: Date) => d.toLocaleDateString('en-CA');

function rangeOf(preset: Preset): [string, string] | null {
  const now = new Date();
  const day = (offset: number) => new Date(now.getFullYear(), now.getMonth(), now.getDate() + offset);
  switch (preset) {
    case 'today':
      return [iso(now), iso(now)];
    case 'yesterday':
      return [iso(day(-1)), iso(day(-1))];
    case 'week':
      return [iso(day(-6)), iso(now)];
    case 'month':
      return [iso(new Date(now.getFullYear(), now.getMonth(), 1)), iso(now)];
    case 'last-month':
      return [iso(new Date(now.getFullYear(), now.getMonth() - 1, 1)), iso(new Date(now.getFullYear(), now.getMonth(), 0))];
    default:
      return null;
  }
}

function daysBetween(from: string, to: string): number {
  return Math.round((fromIsoDate(to).getTime() - fromIsoDate(from).getTime()) / 86_400_000) + 1;
}

/** قيمة الخلية للعرض. الأرقام تبقى نصوصاً عشرية من الخادم ولا تمر بأرقام JavaScript. */
function display(value: unknown, type: ColumnType): string {
  if (value === null || value === undefined || value === '') return '—';
  switch (type) {
    case 'money':
      return formatMoney(String(value));
    case 'qty':
      return formatQty(String(value));
    case 'percent':
      return `${String(value)}%`;
    case 'bool':
      return value ? 'نعم' : 'لا';
    case 'date':
      return /^\d{4}-\d{2}-\d{2}$/.test(String(value)) ? shortDate(fromIsoDate(String(value))) : String(value);
    case 'datetime':
      return dateTime(new Date(String(value)));
    default:
      return String(value);
  }
}

const isNumeric = (t: ColumnType) => t === 'money' || t === 'qty' || t === 'int' || t === 'percent';

function toneOf(kpi: Kpi): string {
  if (kpi.tone === 'good') return 'good';
  if (kpi.tone === 'bad') return 'bad';
  if (kpi.tone === 'auto' && (kpi.type === 'money' || kpi.type === 'percent')) {
    const v = parse(String(kpi.value));
    if (v.isNegative()) return 'bad';
    if (v.isPositive()) return 'good';
  }
  return '';
}

export function ReportPage() {
  const { key } = useParams();
  const { api, session } = useSession();
  const def = reportByKey(key);

  const [preset, setPreset] = useState<Preset>('today');
  const [from, setFrom] = useState(() => rangeOf('today')![0]);
  const [to, setTo] = useState(() => rangeOf('today')![1]);
  const [sort, setSort] = useState<'revenue' | 'quantity' | 'profit'>('revenue');
  const [priceType, setPriceType] = useState<'sale' | 'purchase'>('sale');
  const [data, setData] = useState<ReportData | null>(null);
  const [generatedAt, setGeneratedAt] = useState<string | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<ApiError | null>(null);
  const [exporting, setExporting] = useState<'pdf' | 'xlsx' | null>(null);

  const rangeError = useMemo(() => {
    if (!def?.usesPeriod) return null;
    if (!from || !to) return 'اختر تاريخ البداية والنهاية.';
    if (to < from) return 'تاريخ النهاية قبل تاريخ البداية.';
    if (daysBetween(from, to) > MAX_DAYS) return `أقصى مدة للتقرير ${MAX_DAYS} يوماً.`;
    return null;
  }, [def, from, to]);

  const query = useMemo(() => {
    const q: Record<string, string | undefined> = {};
    if (def?.usesPeriod) {
      q.from = from;
      q.to = to;
    }
    if (def?.key === 'sales-by-product') q.sort = sort;
    if (def?.key === 'price-changes') q.price_type = priceType;
    return q;
  }, [def, from, to, sort, priceType]);

  const load = useCallback(async () => {
    if (!def || rangeError) return;
    setLoading(true);
    setError(null);
    try {
      const body = await api.get<{ data: ReportData; meta?: { generated_at?: string } }>(`/reports/${def.key}`, query);
      setData(body.data);
      setGeneratedAt(body.meta?.generated_at ?? null);
    } catch (e) {
      setData(null);
      setError(e instanceof ApiError ? e : new ApiError('تعذر تحميل التقرير.'));
    } finally {
      setLoading(false);
    }
  }, [api, def, query, rangeError]);

  useEffect(() => {
    void load();
  }, [load]);

  if (!def || !canSee(def, session.user.permissions)) return <Navigate to="/reports" replace />;

  function choose(p: Preset) {
    setPreset(p);
    const r = rangeOf(p);
    if (r) {
      setFrom(r[0]);
      setTo(r[1]);
    }
  }

  async function exportAs(format: 'pdf' | 'xlsx') {
    if (!def) return;
    setExporting(format);
    setError(null);
    try {
      const { blob, filename } = await api.download(`/reports/${def.key}`, { ...query, format });
      const name = filename ?? `${def.key}${def.usesPeriod ? `_${from}_${to}` : ''}.${format}`;
      const url = URL.createObjectURL(blob);
      const a = document.createElement('a');
      a.href = url;
      a.download = name;
      document.body.append(a);
      a.click();
      a.remove();
      setTimeout(() => URL.revokeObjectURL(url), 10_000);
    } catch (e) {
      setError(e instanceof ApiError ? e : new ApiError('تعذر تصدير الملف.'));
    } finally {
      setExporting(null);
    }
  }

  const kpis = data ? def.kpis(data).filter((k) => k.value !== undefined && k.value !== null) : [];
  const sections: Section[] = data ? def.sections(data) : [];

  return (
    <>
      <Link to="/reports" className="back-link">
        <Icon name="arrowLeft" size={18} />
        التقارير
      </Link>
      <div className="page-head">
        <div>
          <h1>{def.title}</h1>
          <p>
            {def.usesPeriod
              ? from === to
                ? shortDate(fromIsoDate(from || iso(new Date())))
                : `${from ? shortDate(fromIsoDate(from)) : '…'} – ${to ? shortDate(fromIsoDate(to)) : '…'}`
              : 'الوضع الحالي'}
            {generatedAt && <> · حُدّث {dateTime(new Date(generatedAt))}</>}
          </p>
        </div>
        <div className="actions">
          <button type="button" className="btn btn-ghost" disabled={exporting !== null || !!rangeError} onClick={() => void exportAs('pdf')}>
            {exporting === 'pdf' ? <span className="spinner" /> : <Icon name="file" size={20} />}
            PDF
          </button>
          <button type="button" className="btn btn-ghost" disabled={exporting !== null || !!rangeError} onClick={() => void exportAs('xlsx')}>
            {exporting === 'xlsx' ? <span className="spinner" /> : <Icon name="download" size={20} />}
            Excel
          </button>
        </div>
      </div>

      {(def.usesPeriod || def.key === 'sales-by-product' || def.key === 'price-changes') && (
        <div className="card report-filters">
          {def.usesPeriod && (
            <>
              <div className="chips-row" role="tablist" aria-label="الفترة">
                {PRESETS.map(([p, label]) => (
                  <button key={p} type="button" role="tab" aria-selected={preset === p} className={preset === p ? 'on' : ''} onClick={() => choose(p)}>
                    {label}
                  </button>
                ))}
              </div>
              {preset === 'custom' && (
                <div className="range">
                  <label className="date-field">
                    <span>من</span>
                    <input type="date" className="input num" value={from} max={to || undefined} onChange={(e) => setFrom(e.target.value)} />
                  </label>
                  <label className="date-field">
                    <span>إلى</span>
                    <input type="date" className="input num" value={to} min={from || undefined} onChange={(e) => setTo(e.target.value)} />
                  </label>
                </div>
              )}
            </>
          )}
          {def.key === 'sales-by-product' && (
            <label className="inline-select">
              <span>الترتيب حسب</span>
              <select className="input" value={sort} onChange={(e) => setSort(e.target.value as typeof sort)}>
                <option value="revenue">الإيراد</option>
                <option value="profit">الربح</option>
                <option value="quantity">الكمية</option>
              </select>
            </label>
          )}
          {def.key === 'price-changes' && (
            <label className="inline-select">
              <span>نوع السعر</span>
              <select className="input" value={priceType} onChange={(e) => setPriceType(e.target.value as typeof priceType)}>
                <option value="sale">سعر البيع</option>
                <option value="purchase">سعر الشراء</option>
              </select>
            </label>
          )}
        </div>
      )}

      {rangeError && (
        <div className="alert alert-warning" role="alert" style={{ marginBottom: 12 }}>
          <Icon name="alert" size={20} />
          {rangeError}
        </div>
      )}
      {error && (
        <div className="alert alert-warning" role="alert" style={{ marginBottom: 12 }}>
          <Icon name={error.isOffline ? 'cloudOff' : 'alert'} size={20} />
          {error.isOffline ? 'التقارير تحتاج اتصالاً بالخادم.' : error.message}
        </div>
      )}

      {loading && !data && <div className="skeleton" style={{ height: 320 }} />}

      {data && (
        <div className={loading ? 'report-body loading' : 'report-body'}>
          {kpis.length > 0 && (
            <div className="report-kpis">
              {kpis.map((k) => (
                <div key={k.label} className="card report-kpi">
                  <span className="label">{k.label}</span>
                  <strong className={`num ${toneOf(k)}`}>{display(k.value, k.type)}</strong>
                </div>
              ))}
            </div>
          )}

          {sections.map((s) => (
            <section key={s.title} className="card table-card report-section">
              <h2>{s.title}</h2>
              {s.rows.length === 0 ? (
                <p className="muted report-empty">لا بيانات في هذه الفترة.</p>
              ) : s.columns.length === 2 && s.columns[0][0] === 'label' && s.columns[1][0] === 'value' ? (
                // قائمة بنود (الأرباح والخسائر): سطر لكل بند بدل جدول
                <div className="statement">
                  {s.rows.map((row) => {
                    const label = String(row.label);
                    const value = parse(String(row.value ?? '0'));
                    const strong = label === 'صافي المبيعات' || label === 'الربح الإجمالي' || label === 'صافي الربح';
                    return (
                      <div key={label} className={`statement-row${strong ? ' strong' : ''}`}>
                        <span>{label}</span>
                        <span className={`num ${value.isNegative() ? 'bad' : strong && value.isPositive() ? 'good' : ''}`}>{display(row.value, 'money')}</span>
                      </div>
                    );
                  })}
                </div>
              ) : (
                <table className="table">
                  <thead>
                    <tr>
                      {s.columns.map(([k, label, type]) => (
                        <th key={k} className={isNumeric(type) ? 'end' : undefined}>
                          {label}
                        </th>
                      ))}
                    </tr>
                  </thead>
                  <tbody>
                    {s.rows.map((row, i) => (
                      <tr key={i}>
                        {s.columns.map(([k, label, type]) => (
                          <td key={k} data-label={label} className={isNumeric(type) ? 'end num' : undefined}>
                            {k === 'unit_code' ? (UNIT_SHORT[String(row[k])] ?? display(row[k], type)) : display(row[k], type)}
                          </td>
                        ))}
                      </tr>
                    ))}
                  </tbody>
                  {s.totals && (
                    <tfoot>
                      <tr>
                        {s.columns.map(([k, label, type]) => (
                          <td key={k} data-label={label} className={isNumeric(type) ? 'end num' : undefined}>
                            {k in s.totals! ? display(s.totals![k], type) : ''}
                          </td>
                        ))}
                      </tr>
                    </tfoot>
                  )}
                </table>
              )}
            </section>
          ))}
        </div>
      )}
    </>
  );
}
