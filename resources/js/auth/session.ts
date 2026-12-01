import { uuid } from '../lib/uuid';

/** جلسة المتصفح: تبقى بعد إغلاق الصفحة حتى يُسجَّل الخروج أو يرفض الخادم الـ Token. */
export interface SessionUser {
  id: number;
  name: string;
  username: string | null;
  branchName: string | null;
  roles: string[];
  permissions: string[];
}

export interface Session {
  serverUrl: string;
  token: string;
  deviceUuid: string;
  /** كود الجهاز من الخادم (A01) يدخل في أرقام الفواتير. */
  deviceCode: string;
  user: SessionUser;
}

const SESSION_KEY = 'fm.session';
const DEVICE_KEY = 'fm.device_uuid';
const SERVER_KEY = 'fm.server_url';

export const can = (user: SessionUser | undefined, permission: string) => !!user?.permissions.includes(permission);
export const isAdmin = (user: SessionUser) => user.roles.includes('admin');
export const isCashier = (user: SessionUser) => user.roles.includes('cashier');
export const isInventoryManager = (user: SessionUser) => user.roles.includes('inventory_manager');

/** من رد الخادم (UserResource): الفرع متداخل في branch. */
export function userFromApi(json: Record<string, unknown>): SessionUser {
  const branch = json.branch as { name_ar?: string } | null | undefined;
  return {
    id: Number(json.id),
    name: String(json.name ?? ''),
    username: (json.username as string | null) ?? null,
    branchName: branch?.name_ar ?? null,
    roles: ((json.roles as unknown[]) ?? []).map(String),
    permissions: ((json.permissions as unknown[]) ?? []).map(String),
  };
}

export function loadSession(): Session | null {
  try {
    const raw = localStorage.getItem(SESSION_KEY);
    return raw ? (JSON.parse(raw) as Session) : null;
  } catch {
    return null; // جلسة تالفة ← تسجيل دخول جديد
  }
}

export function saveSession(session: Session | null): void {
  try {
    if (session) localStorage.setItem(SESSION_KEY, JSON.stringify(session));
    else localStorage.removeItem(SESSION_KEY);
  } catch {
    // التخزين غير متاح (وضع التصفح الخاص): تبقى الجلسة في الذاكرة فقط
  }
}

/** معرّف ثابت لهذا المتصفح، يسجله الخادم كجهاز (إدارة الأجهزة وأرقام الفواتير). */
export function deviceUuid(): string {
  try {
    let id = localStorage.getItem(DEVICE_KEY);
    if (!id) {
      id = uuid();
      localStorage.setItem(DEVICE_KEY, id);
    }
    return id;
  } catch {
    return uuid();
  }
}

export function lastServerUrl(): string | null {
  try {
    return localStorage.getItem(SERVER_KEY);
  } catch {
    return null;
  }
}

export function rememberServerUrl(url: string): void {
  try {
    localStorage.setItem(SERVER_KEY, url);
  } catch {
    // لا شيء
  }
}

/** اسم افتراضي للجهاز من المتصفح والنظام: "Chrome · Windows". */
export function defaultDeviceName(): string {
  const ua = navigator.userAgent;
  const browser = /Edg\//.test(ua) ? 'Edge' : /Chrome\//.test(ua) ? 'Chrome' : /Firefox\//.test(ua) ? 'Firefox' : /Safari\//.test(ua) ? 'Safari' : 'متصفح';
  const os = /Android/.test(ua) ? 'Android' : /iPhone|iPad/.test(ua) ? 'iOS' : /Windows/.test(ua) ? 'Windows' : /Mac OS/.test(ua) ? 'macOS' : 'Linux';
  return `${browser} · ${os}`;
}
