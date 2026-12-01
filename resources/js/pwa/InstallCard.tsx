import { useState } from 'react';
import { Icon } from '../components/Icon';
import { isIos, useInstall } from './pwa';

/** بطاقة "ثبّت التطبيق": زر مباشر في Chrome و Edge و Android، وتعليمات على iPhone. */
export function InstallCard() {
  const { canInstall, installed, install } = useInstall();
  const [dismissed, setDismissed] = useState(false);

  if (installed) {
    return (
      <div className="install-card done">
        <Icon name="shield" size={20} />
        التطبيق مثبّت على هذا الجهاز.
      </div>
    );
  }
  if (dismissed) return null;

  if (canInstall) {
    return (
      <div className="install-card">
        <img src="/icons/icon-192.png" alt="" width={44} height={44} />
        <div className="grow">
          <strong>ثبّت FreshMarket كتطبيق</strong>
          <small>أيقونة على الشاشة، ويفتح بملء الشاشة ويعمل دون إنترنت.</small>
        </div>
        <button type="button" className="btn btn-accent" onClick={() => void install()}>
          تثبيت
        </button>
      </div>
    );
  }

  if (isIos()) {
    return (
      <div className="install-card">
        <img src="/icons/icon-192.png" alt="" width={44} height={44} />
        <div className="grow">
          <strong>ثبّت FreshMarket على iPhone</strong>
          <small>من Safari: اضغط زر المشاركة ثم «إضافة إلى الشاشة الرئيسية».</small>
        </div>
        <button type="button" className="icon-btn" onClick={() => setDismissed(true)} aria-label="إخفاء">
          <Icon name="close" size={18} />
        </button>
      </div>
    );
  }

  return null;
}
