import { useEffect, useState } from 'react';

/** حدث المتصفح الذي يسمح بعرض نافذة "تثبيت التطبيق" (Chrome و Edge و Android). */
interface BeforeInstallPromptEvent extends Event {
  prompt(): Promise<void>;
  userChoice: Promise<{ outcome: 'accepted' | 'dismissed' }>;
}

let deferred: BeforeInstallPromptEvent | null = null;
const listeners = new Set<() => void>();
const notify = () => listeners.forEach((l) => l());

/**
 * يسجّل الـ Service Worker في نسخة النشر فقط. في وضع التطوير (npm run dev)
 * الملفات تأتي من Vite مباشرة، والتخزين المؤقت يخفي التعديلات، فلا نسجّله.
 */
export function registerPwa(): void {
  window.addEventListener('beforeinstallprompt', (e) => {
    e.preventDefault();
    deferred = e as BeforeInstallPromptEvent;
    notify();
  });
  window.addEventListener('appinstalled', () => {
    deferred = null;
    notify();
  });

  if (!('serviceWorker' in navigator)) return;
  if (import.meta.env.PROD) {
    window.addEventListener('load', () => {
      void navigator.serviceWorker.register('/sw.js', { scope: '/' });
      // بعد كل فتح للموقع: احفظ كل أجزاء الواجهة (الصفحات المحمّلة عند الطلب) لتعمل دون اتصال
      void navigator.serviceWorker.ready.then((reg) => reg.active?.postMessage({ type: 'precache-build' }));
    });
  } else {
    // نسخة قديمة مسجلة من تجربة نشر سابقة على نفس العنوان تعطّل التطوير: نلغيها
    void navigator.serviceWorker.getRegistrations().then((regs) => regs.forEach((r) => void r.unregister()));
  }
}

export const isStandalone = (): boolean =>
  window.matchMedia('(display-mode: standalone)').matches || (navigator as Navigator & { standalone?: boolean }).standalone === true;

export const isIos = (): boolean => /iPhone|iPad|iPod/.test(navigator.userAgent);

/** هل يمكن عرض زر التثبيت، ودالة عرض نافذة التثبيت. */
export function useInstall(): { canInstall: boolean; installed: boolean; install: () => Promise<boolean> } {
  const [, force] = useState(0);
  useEffect(() => {
    const l = () => force((n) => n + 1);
    listeners.add(l);
    return () => {
      listeners.delete(l);
    };
  }, []);

  return {
    canInstall: deferred !== null,
    installed: isStandalone(),
    install: async () => {
      if (!deferred) return false;
      await deferred.prompt();
      const { outcome } = await deferred.userChoice;
      deferred = null;
      notify();
      return outcome === 'accepted';
    },
  };
}
