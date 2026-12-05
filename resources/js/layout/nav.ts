import type { IconName } from '../components/Icon';
import { isAdmin, isCashier, isInventoryManager, type SessionUser } from '../auth/session';

export interface NavItem {
  to: string;
  label: string;
  icon: IconName;
}

const ITEMS = {
  dashboard: { to: '/dashboard', label: 'الرئيسية', icon: 'home' },
  pos: { to: '/pos', label: 'البيع', icon: 'cart' },
  invoices: { to: '/invoices', label: 'الفواتير', icon: 'receipt' },
  customers: { to: '/customers', label: 'العملاء', icon: 'users' },
  cash: { to: '/cash', label: 'الصندوق', icon: 'wallet' },
  stock: { to: '/stock', label: 'المخزون', icon: 'box' },
  purchases: { to: '/purchases', label: 'المشتريات', icon: 'truck' },
  products: { to: '/products', label: 'المنتجات', icon: 'grid' },
  prices: { to: '/prices', label: 'أسعار اليوم', icon: 'tag' },
  reports: { to: '/reports', label: 'التقارير', icon: 'chart' },
  users: { to: '/users', label: 'المستخدمون', icon: 'user' },
  audit: { to: '/audit', label: 'سجل النشاط', icon: 'shield' },
  more: { to: '/more', label: 'المزيد', icon: 'menu' },
} satisfies Record<string, NavItem>;

export type PageKey = keyof typeof ITEMS;
export const PAGES: Record<PageKey, NavItem> = ITEMS;

/**
 * القائمة حسب الدور (القسم 11.1).
 * الجوال: أهم 5 فقط في الشريط السفلي. الكمبيوتر: كل ما يحق له في القائمة الجانبية.
 */
export function navFor(user: SessionUser): { primary: NavItem[]; all: NavItem[] } {
  const i = ITEMS;
  if (isAdmin(user)) {
    return {
      primary: [i.dashboard, i.pos, i.invoices, i.customers, i.more],
      all: [i.dashboard, i.pos, i.invoices, i.customers, i.cash, i.stock, i.purchases, i.products, i.prices, i.reports, i.users, i.audit, i.more],
    };
  }
  if (isInventoryManager(user) && !isCashier(user)) {
    return {
      primary: [i.stock, i.purchases, i.products, i.prices, i.more],
      all: [i.stock, i.purchases, i.products, i.prices, i.reports, i.more],
    };
  }
  return {
    primary: [i.pos, i.invoices, i.customers, i.cash, i.more],
    all: [i.pos, i.invoices, i.customers, i.cash, i.more],
  };
}

/** الصفحة الأولى بعد الدخول. */
export function homeFor(user: SessionUser): string {
  return navFor(user).primary[0].to;
}
