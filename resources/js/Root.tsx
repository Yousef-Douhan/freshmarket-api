import { lazy } from 'react';
import { Navigate, Route, Routes } from 'react-router';
import { useAuth } from './auth/AuthContext';
import { AppShell } from './layout/AppShell';
import { homeFor } from './layout/nav';
import { DashboardPage } from './pages/DashboardPage';
import { LoginPage } from './pages/LoginPage';
import { MorePage } from './pages/MorePage';
import { PosPage } from './pages/PosPage';
import { CartProvider } from './pos/cart';
import { SyncProvider } from './sync/SyncContext';

// الصفحات غير اليومية تُحمَّل عند فتحها أول مرة: الملف الأول أصغر وفتح نقطة البيع أسرع على الجوال.
// الـ Service Worker يحفظ كل الأجزاء مسبقاً، فتعمل كلها دون اتصال أيضاً.
const AuditPage = lazy(() => import('./pages/AuditPage').then((m) => ({ default: m.AuditPage })));
const CashPage = lazy(() => import('./pages/CashPage').then((m) => ({ default: m.CashPage })));
const CustomerPage = lazy(() => import('./pages/CustomerPage').then((m) => ({ default: m.CustomerPage })));
const CustomersPage = lazy(() => import('./pages/CustomersPage').then((m) => ({ default: m.CustomersPage })));
const InvoicePage = lazy(() => import('./pages/InvoicePage').then((m) => ({ default: m.InvoicePage })));
const InvoicesPage = lazy(() => import('./pages/InvoicesPage').then((m) => ({ default: m.InvoicesPage })));
const PurchaseFormPage = lazy(() => import('./pages/PurchaseFormPage').then((m) => ({ default: m.PurchaseFormPage })));
const PurchasePage = lazy(() => import('./pages/PurchasePage').then((m) => ({ default: m.PurchasePage })));
const PurchasesPage = lazy(() => import('./pages/PurchasesPage').then((m) => ({ default: m.PurchasesPage })));
const SupplierPage = lazy(() => import('./pages/SupplierPage').then((m) => ({ default: m.SupplierPage })));
const PricesPage = lazy(() => import('./pages/PricesPage').then((m) => ({ default: m.PricesPage })));
const ReportPage = lazy(() => import('./pages/ReportPage').then((m) => ({ default: m.ReportPage })));
const ReportsPage = lazy(() => import('./pages/ReportsPage').then((m) => ({ default: m.ReportsPage })));
const ProductFormPage = lazy(() => import('./pages/ProductFormPage').then((m) => ({ default: m.ProductFormPage })));
const ProductsPage = lazy(() => import('./pages/ProductsPage').then((m) => ({ default: m.ProductsPage })));
const StockCountPage = lazy(() => import('./pages/StockCountPage').then((m) => ({ default: m.StockCountPage })));
const StockPage = lazy(() => import('./pages/StockPage').then((m) => ({ default: m.StockPage })));
const UsersPage = lazy(() => import('./pages/UsersPage').then((m) => ({ default: m.UsersPage })));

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
            <Route path="/purchases" element={<PurchasesPage />} />
            <Route path="/purchases/new" element={<PurchaseFormPage />} />
            <Route path="/purchases/:id" element={<PurchasePage />} />
            <Route path="/suppliers/:id" element={<SupplierPage />} />
            <Route path="/stock" element={<StockPage />} />
            <Route path="/stock/count/:id" element={<StockCountPage />} />
            <Route path="/reports" element={<ReportsPage />} />
            <Route path="/reports/:key" element={<ReportPage />} />
            <Route path="/users" element={<UsersPage />} />
            <Route path="/audit" element={<AuditPage />} />
            <Route path="/more" element={<MorePage />} />
            <Route path="*" element={<Navigate to={home} replace />} />
          </Route>
        </Routes>
      </CartProvider>
    </SyncProvider>
  );
}
