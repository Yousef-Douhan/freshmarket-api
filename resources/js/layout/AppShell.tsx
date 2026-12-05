import { Suspense, useEffect } from 'react';
import { NavLink, Outlet, useLocation } from 'react-router';
import { useSession } from '../auth/AuthContext';
import { Icon, Logo } from '../components/Icon';
import { SyncPill } from '../sync/SyncPill';
import { useSafeLogout } from './useSafeLogout';
import { navFor } from './nav';

/**
 * الهيكل المتجاوب:
 * - كمبيوتر (900px فأكثر): قائمة جانبية خضراء ثابتة على اليمين.
 * - جوال وتابلت: شريط علوي بالشعار، وشريط تنقل سفلي بأهم 5 صفحات.
 */
export function AppShell() {
  const { session } = useSession();
  const logout = useSafeLogout();
  const { primary, all } = navFor(session.user);
  const initial = Array.from(session.user.name)[0] ?? '؟';
  const { pathname } = useLocation();

  // كل صفحة جديدة تبدأ من الأعلى بدل موضع التمرير في الصفحة السابقة
  useEffect(() => {
    window.scrollTo(0, 0);
  }, [pathname]);

  return (
    <div className="shell">
      <aside className="sidebar" aria-label="القائمة الرئيسية">
        <div className="brand">
          <Logo size={42} />
          <div>
            FreshMarket
            <small>{session.user.branchName ?? 'إدارة محل الخضار'}</small>
          </div>
        </div>
        <nav>
          {all.map((item) => (
            <NavLink key={item.to} to={item.to} className={({ isActive }) => (isActive ? 'active' : undefined)}>
              <Icon name={item.icon} />
              {item.label}
            </NavLink>
          ))}
        </nav>
        <div className="user">
          <span className="avatar" aria-hidden="true">
            {initial}
          </span>
          <div className="meta">
            {session.user.name}
            <small>جهاز {session.deviceCode}</small>
          </div>
          <button type="button" onClick={() => void logout()} aria-label="تسجيل الخروج" title="تسجيل الخروج">
            <Icon name="logout" size={20} />
          </button>
        </div>
      </aside>

      <div>
        <header className="topbar">
          <div className="brand">
            <Logo size={34} />
            FreshMarket
          </div>
          <SyncPill />
        </header>

        <main className="main">
          <Suspense fallback={<div className="skeleton" style={{ height: 320 }} />}>
            <Outlet />
          </Suspense>
        </main>
      </div>

      <nav className="bottom-nav" aria-label="التنقل الرئيسي">
        {primary.map((item) => (
          <NavLink key={item.to} to={item.to} className={({ isActive }) => (isActive ? 'active' : undefined)}>
            <span className="pill">
              <Icon name={item.icon} />
            </span>
            {item.label}
          </NavLink>
        ))}
      </nav>
    </div>
  );
}
