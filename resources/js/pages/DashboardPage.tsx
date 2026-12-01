import { useCallback, useEffect, useState } from 'react';
import { useSession } from '../auth/AuthContext';
import { can } from '../auth/session';
import { Icon, type IconName } from '../components/Icon';
import { ApiError } from '../lib/api';
import { fromIsoDate, fullDate, greeting, weekday } from '../lib/dates';
import { formatMoney, formatQty, parse, ZERO } from '../lib/money';

interface Dashboard {
  date: string;
  my_sales_today: { invoices_count: number; total: string };
  today?: {
    invoices_count: number;
    net_sales: string;
    gross_profit: string;
    net_profit: string;
    expenses_total: string;
    cash_collected: string;
    new_debt: string;
    vs_yesterday: { net_sales_change_percent: string | null };
  };
  last_7_days?: { date: string; invoices_count: number; net_sales: string }[];
  top_products_today?: { product_id: number; product_name_ar: string; unit_code: string; quantity: string; revenue: string }[];
  balances?: { receivables: string; payables: string; stock_value: string };
  stock_alerts?: { low_count?: number; out_of_stock_count?: number; expiring_within_3_days?: number };
  sales_needing_review?: number;
}

export function DashboardPage() {
  const { session, api } = useSession();
  const [data, setData] = useState<Dashboard | null>(null);
  const [error, setError] = useState<ApiError | null>(null);
  const [loading, setLoading] = useState(true);

  const load = useCallback(async () => {
    setLoading(true);
    setError(null);
    try {
      const body = await api.get<{ data: Dashboard }>('/dashboard');
      setData(body.data);
    } catch (e) {
      setError(e instanceof ApiError ? e : new ApiError('تعذر تحميل البيانات.'));
    } finally {
      setLoading(false);
    }
  }, [api]);

  useEffect(() => {
    void load();
  }, [load]);

  const now = new Date();
  const firstName = session.user.name.split(' ')[0];

  return (
    <>
      <div className="page-head">
        <div>
          <p>{fullDate(now)}</p>
          <h1>
            {greeting(now)}، {firstName}
          </h1>
        </div>
        <button type="button" className="btn btn-ghost" onClick={() => void load()} disabled={loading}>
          <Icon name="refresh" size={18} />
          تحديث
        </button>
      </div>

      {error && (
        <div className="alert alert-warning" role="alert" style={{ marginBottom: 16 }}>
          <Icon name={error.isOffline ? 'cloudOff' : 'alert'} size={20} />
          {error.message}
        </div>
      )}

      {loading && !data ? <DashboardSkeleton /> : data ? <DashboardBody data={data} financial={can(session.user, 'reports.financial')} /> : null}
    </>
  );
}

function DashboardBody({ data, financial }: { data: Dashboard; financial: boolean }) {
  const today = data.today;
  const change = today?.vs_yesterday.net_sales_change_percent;
  const changeNum = change == null ? null : Number(change);

  return (
    <div className="dash">
      <section className="hero span-8" aria-label="مبيعات اليوم">
        <div className="label">{financial ? 'صافي مبيعات اليوم' : 'مبيعاتي اليوم'}</div>
        <div className="value num">
          {formatMoney(financial && today ? today.net_sales : data.my_sales_today.total, { currency: null })}
          <small>₪</small>
        </div>
        <div className="chips">
          <span className="chip">
            <Icon name="receipt" size={16} />
            {financial && today ? today.invoices_count : data.my_sales_today.invoices_count} فاتورة
          </span>
          {financial && today && (
            <span className="chip">الربح {formatMoney(today.gross_profit)}</span>
          )}
          {changeNum !== null && (
            <span className={`chip ${changeNum >= 0 ? 'up' : 'down'}`}>
              <Icon name={changeNum >= 0 ? 'trendUp' : 'trendDown'} size={16} />
              <span className="num">{Math.abs(changeNum).toFixed(1)}%</span> عن أمس
            </span>
          )}
        </div>
      </section>

      {data.stock_alerts || data.balances ? (
        <section className="card panel span-4" aria-label="تنبيهات">
          <div className="panel-head">
            <h2>تنبيهات</h2>
          </div>
          {data.stock_alerts && (
            <div className="list-row">
              <span className="lead" style={{ background: 'var(--accent-soft)', color: 'var(--accent)' }}>
                <Icon name="alert" size={20} />
              </span>
              <div className="grow">
                <div className="title">
                  {(data.stock_alerts.low_count ?? 0) === 0
                    ? 'لا توجد منتجات قاربت على النفاد'
                    : `${data.stock_alerts.low_count} منتجات قاربت على النفاد`}
                </div>
                <div className="sub">
                  نفد {data.stock_alerts.out_of_stock_count ?? 0} · ينتهي خلال 3 أيام {data.stock_alerts.expiring_within_3_days ?? 0}
                </div>
              </div>
            </div>
          )}
          {data.balances && (
            <div className="list-row">
              <span className="lead" style={{ background: 'var(--primary-soft)', color: 'var(--primary)' }}>
                <Icon name="users" size={20} />
              </span>
              <div className="grow">
                <div className="title">ديون العملاء</div>
                <div className="sub">المستحق للموردين {formatMoney(data.balances.payables)}</div>
              </div>
              <strong className="num" style={{ color: 'var(--danger)' }}>
                {formatMoney(data.balances.receivables)}
              </strong>
            </div>
          )}
          {(data.sales_needing_review ?? 0) > 0 && (
            <div className="list-row">
              <span className="lead" style={{ background: 'var(--warning-soft)', color: 'var(--warning)' }}>
                <Icon name="shield" size={20} />
              </span>
              <div className="grow">
                <div className="title">{data.sales_needing_review} فواتير تحتاج مراجعة</div>
                <div className="sub">أسعار أو ديون خارج الصلاحيات أثناء العمل دون اتصال</div>
              </div>
            </div>
          )}
        </section>
      ) : null}

      {today && (
        <div className="kpis">
          <Kpi icon="wallet" label="نقد محصّل" value={today.cash_collected} />
          <Kpi icon="users" label="ديون جديدة" value={today.new_debt} accent danger={parse(today.new_debt).gt(ZERO)} />
          <Kpi icon="receipt" label="مصروفات" value={today.expenses_total} accent />
          <Kpi icon="trendUp" label="صافي الربح" value={today.net_profit} danger={parse(today.net_profit).lt(ZERO)} />
        </div>
      )}

      {data.last_7_days && <WeekChart days={data.last_7_days} today={data.date} />}

      {data.top_products_today && (
        <section className="card panel span-4" aria-label="الأكثر مبيعاً اليوم">
          <div className="panel-head">
            <h2>الأكثر مبيعاً اليوم</h2>
          </div>
          {data.top_products_today.length === 0 ? (
            <p className="muted" style={{ margin: 0 }}>
              لا مبيعات بعد اليوم.
            </p>
          ) : (
            data.top_products_today.map((p) => (
              <div className="list-row" key={p.product_id}>
                <span className="lead" style={{ background: 'var(--surface-2)' }}>
                  <img src={`/illus/${illustrationFor(p.product_name_ar)}.svg`} alt="" />
                </span>
                <div className="grow">
                  <div className="title">{p.product_name_ar}</div>
                  <div className="sub num">{formatQty(p.quantity)}</div>
                </div>
                <strong className="num">{formatMoney(p.revenue)}</strong>
              </div>
            ))
          )}
        </section>
      )}
    </div>
  );
}

function Kpi({ icon, label, value, accent, danger }: { icon: IconName; label: string; value: string; accent?: boolean; danger?: boolean }) {
  return (
    <div className="card kpi">
      <span className={`icon${accent ? ' accent' : ''}`}>
        <Icon name={icon} size={20} />
      </span>
      <span className="label">{label}</span>
      <span className={`value num${danger ? ' danger' : ''}`}>{formatMoney(value)}</span>
    </div>
  );
}

function WeekChart({ days, today }: { days: { date: string; net_sales: string }[]; today: string }) {
  const max = days.reduce((m, d) => (parse(d.net_sales).gt(m) ? parse(d.net_sales) : m), ZERO);
  return (
    <section className="card panel span-8" aria-label="مبيعات آخر 7 أيام">
      <div className="panel-head">
        <h2>آخر 7 أيام</h2>
        <span className="muted" style={{ fontSize: 13 }}>
          صافي المبيعات
        </span>
      </div>
      <div className="bars">
        {days.map((d) => {
          const value = parse(d.net_sales);
          const pct = max.isZero() ? 0 : value.div(max).mul(100).toNumber();
          return (
            <div key={d.date} className={`bar${d.date === today ? ' today' : ''}`}>
              <span className="amount num">{value.isZero() ? '' : formatMoney(value, { scale: 0, currency: null })}</span>
              <span className="fill" style={{ height: `${Math.max(pct, 3)}%` }} />
              <span className="day">{d.date === today ? 'اليوم' : weekday(fromIsoDate(d.date))}</span>
            </div>
          );
        })}
      </div>
    </section>
  );
}

function DashboardSkeleton() {
  return (
    <div className="dash" aria-busy="true">
      <div className="skeleton span-8" style={{ height: 170 }} />
      <div className="skeleton span-4" style={{ height: 170 }} />
      <div className="skeleton" style={{ height: 110 }} />
      <div className="skeleton span-8" style={{ height: 240 }} />
    </div>
  );
}

const ILLUSTRATIONS: [string, string][] = [
  ['طماطم', 'tomato'], ['بندورة', 'tomato'], ['خيار', 'cucumber'], ['بطاطا', 'potato'], ['بصل', 'onion'],
  ['كوسا', 'zucchini'], ['باذنجان', 'eggplant'], ['فلفل', 'pepper'], ['جزر', 'carrot'], ['ليمون', 'lemon'],
  ['ثوم', 'garlic'], ['موز', 'banana'], ['تفاح', 'apple'], ['برتقال', 'orange'], ['عنب', 'grapes'],
  ['فراولة', 'strawberry'], ['بطيخ', 'watermelon'], ['مانجا', 'mango'], ['مانجو', 'mango'], ['نعناع', 'mint'],
  ['بقدونس', 'parsley'], ['خس', 'lettuce'],
];

/** رسمة المنتج من اسمه العربي، وإن لم تُعرف فرسمة عامة. */
export function illustrationFor(name: string): string {
  return ILLUSTRATIONS.find(([key]) => name.includes(key))?.[1] ?? 'lettuce';
}
