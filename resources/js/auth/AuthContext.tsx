import { createContext, useCallback, useContext, useMemo, useState, type ReactNode } from 'react';
import { ApiError, createApi, normalizeServerUrl, type ApiClient } from '../lib/api';
import { deviceUuid, loadSession, rememberServerUrl, saveSession, userFromApi, type Session } from './session';

export const APP_VERSION = '0.1.0';

interface LoginInput {
  serverUrl: string;
  login: string;
  password: string;
  deviceName: string;
}

interface AuthState {
  session: Session | null;
  /** عميل API بالـ Token الحالي، أو null قبل الدخول. */
  api: ApiClient | null;
  login(input: LoginInput): Promise<void>;
  logout(): Promise<void>;
  refreshUser(): Promise<void>;
}

const AuthContext = createContext<AuthState | null>(null);

export function AuthProvider({ children }: { children: ReactNode }) {
  const [session, setSession] = useState<Session | null>(loadSession);

  const update = useCallback((next: Session | null) => {
    saveSession(next);
    setSession(next);
  }, []);

  const api = useMemo(
    () =>
      session
        ? createApi({ serverUrl: session.serverUrl, token: session.token, onUnauthenticated: () => update(null) })
        : null,
    [session, update],
  );

  const login = useCallback(
    async ({ serverUrl, login, password, deviceName }: LoginInput) => {
      const url = normalizeServerUrl(serverUrl);
      const uuid = deviceUuid();
      const body = await createApi({ serverUrl: url }).post<{ data?: Record<string, unknown> }>('/auth/login', {
        login: login.trim(),
        password,
        device: { uuid, name: deviceName.trim() || 'متصفح', platform: 'web', app_version: APP_VERSION },
      });

      const data = body.data;
      const device = data?.device as { code?: string } | undefined;
      if (!data || typeof data.token !== 'string' || !device?.code) {
        throw new ApiError('رد غير متوقع من الخادم. تأكد من عنوان الخادم.');
      }

      rememberServerUrl(url);
      update({
        serverUrl: url,
        token: data.token,
        deviceUuid: uuid,
        deviceCode: device.code,
        user: userFromApi(data.user as Record<string, unknown>),
      });
    },
    [update],
  );

  const logout = useCallback(async () => {
    try {
      await api?.post('/auth/logout');
    } catch {
      // دون اتصال: نحذف الجلسة محلياً، والـ Token يُلغى من إدارة الأجهزة على الخادم إن لزم
    }
    update(null);
  }, [api, update]);

  /** يحدّث الصلاحيات والاسم من الخادم. دون اتصال يبقى ما هو محفوظ. */
  const refreshUser = useCallback(async () => {
    if (!api || !session) return;
    try {
      const body = await api.get<{ data?: { user?: Record<string, unknown> } }>('/me');
      if (body.data?.user) update({ ...session, user: userFromApi(body.data.user) });
    } catch (e) {
      if (!(e instanceof ApiError) || (!e.isOffline && !e.isUnauthenticated)) throw e;
    }
  }, [api, session, update]);

  const value = useMemo(() => ({ session, api, login, logout, refreshUser }), [session, api, login, logout, refreshUser]);
  return <AuthContext.Provider value={value}>{children}</AuthContext.Provider>;
}

export function useAuth(): AuthState {
  const ctx = useContext(AuthContext);
  if (!ctx) throw new Error('useAuth خارج AuthProvider');
  return ctx;
}

/** للصفحات بعد الدخول فقط: الجلسة وعميل الـ API موجودان دائماً. */
export function useSession(): { session: Session; api: ApiClient } {
  const { session, api } = useAuth();
  if (!session || !api) throw new Error('لا توجد جلسة');
  return { session, api };
}
