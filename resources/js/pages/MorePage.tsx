import { useSession, APP_VERSION } from '../auth/AuthContext';
import { useSafeLogout } from '../layout/useSafeLogout';
import { Icon } from '../components/Icon';
import { InstallCard } from '../pwa/InstallCard';

export function MorePage() {
  const { session } = useSession();
  const logout = useSafeLogout();
  const u = session.user;

  const rows: [string, string][] = [
    ['الاسم', u.name],
    ['اسم المستخدم', u.username ?? '—'],
    ['الفرع', u.branchName ?? '—'],
    ['الأدوار', u.roles.join('، ') || '—'],
    ['عدد الصلاحيات', String(u.permissions.length)],
    ['كود الجهاز', session.deviceCode],
    ['الخادم', session.serverUrl],
    ['الإصدار', APP_VERSION],
  ];

  return (
    <>
      <div className="page-head">
        <h1>المزيد</h1>
      </div>
      <div style={{ maxWidth: 640, marginBottom: 16 }}>
        <InstallCard />
      </div>
      <section className="card panel" style={{ maxWidth: 640 }}>
        {rows.map(([label, value]) => (
          <div className="list-row" key={label}>
            <div className="grow muted">{label}</div>
            <div style={{ fontWeight: 600 }} dir={label === 'الخادم' ? 'ltr' : undefined}>
              {value}
            </div>
          </div>
        ))}
      </section>
      <button type="button" className="btn btn-ghost" style={{ marginTop: 16, color: 'var(--danger)' }} onClick={() => void logout()}>
        <Icon name="logout" size={20} />
        تسجيل الخروج
      </button>
    </>
  );
}
