export type RoleName = 'admin' | 'cashier' | 'inventory_manager';

export interface ManagedUser {
  id: number;
  name: string;
  username: string;
  phone: string | null;
  role: RoleName | null;
  is_active: boolean;
  has_pin: boolean;
  last_login_at: string | null;
  devices_count?: number;
  is_me: boolean;
}

export interface ManagedDevice {
  id: number;
  uuid: string;
  code: string;
  name: string;
  platform: string | null;
  app_version: string | null;
  user: { id: number; name: string } | null;
  last_push_at: string | null;
  last_pull_at: string | null;
  registered_at: string | null;
  revoked_at: string | null;
  is_current: boolean;
}

export interface RoleInfo {
  name: RoleName;
  label: string;
  permissions: { name: string; label: string }[];
}

export const ROLE_LABEL: Record<RoleName, string> = {
  admin: 'مدير',
  cashier: 'كاشير',
  inventory_manager: 'مسؤول مخزون',
};

export const ROLE_HINT: Record<RoleName, string> = {
  admin: 'كل الصلاحيات: التقارير والأسعار والمستخدمين.',
  cashier: 'البيع والفواتير والعملاء والصندوق.',
  inventory_manager: 'المنتجات والأسعار والمشتريات والمخزون.',
};
