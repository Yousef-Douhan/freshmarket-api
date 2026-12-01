import { createContext, useCallback, useContext, useEffect, useMemo, useRef, useState, type ReactNode } from 'react';
import { useLiveQuery } from 'dexie-react-hooks';
import { useSession } from '../auth/AuthContext';
import { db } from '../db/db';
import { ApiError } from '../lib/api';
import { pull } from './pull';
import { push } from './push';

export interface SyncStatus {
  running: boolean;
  /** null = لم يُفحص بعد. */
  online: boolean | null;
  lastSyncAt: Date | null;
  error: string | null;
  /** تحميل البيانات مرة واحدة على الأقل (يمكن البيع دون اتصال). */
  hasData: boolean;
}

interface SyncState extends SyncStatus {
  /** عمليات تنتظر الرفع (pending + deferred). */
  pending: number;
  /** عمليات رفضها الخادم وتحتاج مراجعة. */
  rejected: number;
  syncNow(): Promise<void>;
}

const SyncContext = createContext<SyncState | null>(null);
const INTERVAL_MS = 5 * 60 * 1000;

/**
 * محرك المزامنة (القسم 10.3 و 10.4): يرفع الصندوق الصادر أولاً ثم يسحب التغييرات،
 * حتى لا تُستبدل القيم المحلية (المخزون بعد البيع) بقيم خادم لم تصله الفواتير بعد.
 * يعمل عند الدخول، وكل 5 دقائق، وعند عودة الإنترنت، وبعد كل فاتورة.
 */
export function SyncProvider({ children }: { children: ReactNode }) {
  const { api, session } = useSession();
  const [status, setStatus] = useState<SyncStatus>({ running: false, online: null, lastSyncAt: null, error: null, hasData: false });
  const running = useRef(false);
  const again = useRef(false);

  const pending = useLiveQuery(() => db.outbox.where('status').anyOf('pending', 'deferred').count(), [], 0);
  const rejected = useLiveQuery(() => db.outbox.where('status').anyOf('rejected', 'conflict').count(), [], 0);

  const syncNow = useCallback(async () => {
    if (running.current) {
      again.current = true; // طُلبت مزامنة أثناء أخرى (فاتورة جديدة مثلاً): تُعاد بعد انتهائها
      return;
    }
    running.current = true;
    setStatus((s) => ({ ...s, running: true, error: null }));
    try {
      await push(api);
      await pull(api);
      const now = new Date();
      await db.setValue('last_sync_at', now.toISOString());
      setStatus({ running: false, online: true, lastSyncAt: now, error: null, hasData: true });
    } catch (e) {
      const offline = e instanceof ApiError && e.isOffline;
      const message = e instanceof ApiError ? e.message : `تعذرت المزامنة: ${String(e)}`;
      setStatus((s) => ({ ...s, running: false, online: offline ? false : s.online, error: message }));
    } finally {
      running.current = false;
    }
    if (again.current) {
      again.current = false;
      void syncNow();
    }
  }, [api]);

  // بيانات مستخدم آخر على نفس المتصفح لا تُخلط مع بيانات هذا المستخدم
  useEffect(() => {
    let cancelled = false;
    void (async () => {
      const owner = await db.getValue('owner');
      const me = `${session.serverUrl}|${session.user.id}|${session.deviceCode}`;
      if (owner && owner !== me) await db.clearAll();
      await db.setValue('owner', me);
      const last = await db.getValue('last_sync_at');
      if (!cancelled && last) setStatus((s) => ({ ...s, hasData: true, lastSyncAt: new Date(last) }));
      if (!cancelled) void syncNow();
    })();
    return () => {
      cancelled = true;
    };
  }, [session.serverUrl, session.user.id, session.deviceCode, syncNow]);

  useEffect(() => {
    const timer = setInterval(() => void syncNow(), INTERVAL_MS);
    const onOnline = () => void syncNow();
    window.addEventListener('online', onOnline);
    return () => {
      clearInterval(timer);
      window.removeEventListener('online', onOnline);
    };
  }, [syncNow]);

  const value = useMemo(() => ({ ...status, pending, rejected, syncNow }), [status, pending, rejected, syncNow]);
  return <SyncContext.Provider value={value}>{children}</SyncContext.Provider>;
}

export function useSync(): SyncState {
  const ctx = useContext(SyncContext);
  if (!ctx) throw new Error('useSync خارج SyncProvider');
  return ctx;
}
