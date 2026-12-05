import { Link } from 'react-router';
import { useSession } from '../auth/AuthContext';
import { Icon } from '../components/Icon';
import { canSee, GROUPS, REPORTS } from '../reports/definitions';

/** قائمة التقارير المتاحة لصلاحيات المستخدم، مجمّعة حسب النوع. */
export function ReportsPage() {
  const { session } = useSession();
  const visible = REPORTS.filter((r) => canSee(r, session.user.permissions));

  return (
    <>
      <div className="page-head">
        <div>
          <h1>التقارير</h1>
          <p>{visible.length} تقرير · كل تقرير يُصدَّر PDF أو Excel</p>
        </div>
      </div>

      {visible.length === 0 && (
        <div className="card empty">
          <div className="art">
            <Icon name="lock" size={30} />
          </div>
          <h2>لا تقارير متاحة</h2>
          <p style={{ margin: 0 }}>حسابك لا يملك صلاحية التقارير. اطلبها من المدير.</p>
        </div>
      )}

      {GROUPS.map((group) => {
        const items = visible.filter((r) => r.group === group.key);
        if (items.length === 0) return null;
        return (
          <section key={group.key} className="report-group">
            <h2>{group.title}</h2>
            <div className="report-grid">
              {items.map((r) => (
                <Link key={r.key} to={`/reports/${r.key}`} className="card report-card">
                  <span className="report-icon">
                    <Icon name="chart" size={22} />
                  </span>
                  <span className="grow">
                    <strong>{r.title}</strong>
                    <small>{r.description}</small>
                  </span>
                  {!r.usesPeriod && <span className="tag muted">لحظي</span>}
                </Link>
              ))}
            </div>
          </section>
        );
      })}
    </>
  );
}
