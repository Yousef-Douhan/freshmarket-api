import { useCallback } from 'react';
import { useAuth } from '../auth/AuthContext';
import { db } from '../db/db';
import { useSync } from '../sync/SyncContext';

/**
 * الخروج مع حماية الفواتير: إن بقيت عمليات لم تُرفع نحاول رفعها أولاً،
 * وإن تعذر ذلك (دون اتصال) نحذّر قبل الخروج، لأن بيانات المتصفح تُمسح عند دخول مستخدم آخر.
 */
export function useSafeLogout(): () => Promise<void> {
  const { logout } = useAuth();
  const sync = useSync();

  return useCallback(async () => {
    if (sync.pending > 0) await sync.syncNow();
    const left = await db.outbox.where('status').anyOf('pending', 'deferred').count();
    if (left > 0 && !window.confirm(`يوجد ${left} عمليات لم تُرفع للخادم بعد (لا يوجد اتصال). إذا خرجت ودخل مستخدم آخر ستضيع. هل تريد الخروج؟`)) {
      return;
    }
    await logout();
  }, [logout, sync]);
}
