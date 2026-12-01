import { Navigate, Route, Routes } from 'react-router';
import { useAuth } from './auth/AuthContext';
import { AppShell } from './layout/AppShell';
import { homeFor } from './layout/nav';
import { DashboardPage } from './pages/DashboardPage';
import { LoginPage } from './pages/LoginPage';
import { MorePage } from './pages/MorePage';
import { SoonPage } from './pages/SoonPage';

export function App() {
  const { session } = useAuth();

  if (!session) {
    return (
      <Routes>
        <Route path="/login" element={<LoginPage />} />
        <Route path="*" element={<Navigate to="/login" replace />} />
      </Routes>
    );
  }

  const home = homeFor(session.user);
  return (
    <Routes>
      <Route element={<AppShell />}>
        <Route path="/dashboard" element={<DashboardPage />} />
        <Route path="/more" element={<MorePage />} />
        {['/pos', '/invoices', '/customers', '/cash', '/stock', '/purchases', '/products', '/prices'].map((path) => (
          <Route key={path} path={path} element={<SoonPage />} />
        ))}
        <Route path="*" element={<Navigate to={home} replace />} />
      </Route>
    </Routes>
  );
}
