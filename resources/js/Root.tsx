import { Navigate, Route, Routes } from 'react-router';
import { useAuth } from './auth/AuthContext';
import { AppShell } from './layout/AppShell';
import { homeFor } from './layout/nav';
import { CashPage } from './pages/CashPage';
import { CustomerPage } from './pages/CustomerPage';
import { CustomersPage } from './pages/CustomersPage';
import { DashboardPage } from './pages/DashboardPage';
import { InvoicePage } from './pages/InvoicePage';
import { InvoicesPage } from './pages/InvoicesPage';
import { LoginPage } from './pages/LoginPage';
import { MorePage } from './pages/MorePage';
import { PosPage } from './pages/PosPage';
import { PricesPage } from './pages/PricesPage';
import { ProductFormPage } from './pages/ProductFormPage';
import { ProductsPage } from './pages/ProductsPage';
import { SoonPage } from './pages/SoonPage';
import { StockCountPage } from './pages/StockCountPage';
import { StockPage } from './pages/StockPage';
import { CartProvider } from './pos/cart';
import { SyncProvider } from './sync/SyncContext';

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
  // المزامنة والسلة فوق كل الصفحات: الانتقال بين الصفحات لا يوقف المزامنة ولا يفرّغ السلة
  return (
    <SyncProvider>
      <CartProvider>
        <Routes>
          <Route element={<AppShell />}>
            <Route path="/dashboard" element={<DashboardPage />} />
            <Route path="/pos" element={<PosPage />} />
            <Route path="/invoices" element={<InvoicesPage />} />
            <Route path="/invoices/:id" element={<InvoicePage />} />
            <Route path="/customers" element={<CustomersPage />} />
            <Route path="/customers/:id" element={<CustomerPage />} />
            <Route path="/cash" element={<CashPage />} />
            <Route path="/products" element={<ProductsPage />} />
            <Route path="/products/:id" element={<ProductFormPage />} />
            <Route path="/prices" element={<PricesPage />} />
            <Route path="/stock" element={<StockPage />} />
            <Route path="/stock/count/:id" element={<StockCountPage />} />
            <Route path="/more" element={<MorePage />} />
            {['/purchases'].map((path) => (
              <Route key={path} path={path} element={<SoonPage />} />
            ))}
            <Route path="*" element={<Navigate to={home} replace />} />
          </Route>
        </Routes>
      </CartProvider>
    </SyncProvider>
  );
}
