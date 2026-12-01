import { useEffect, useRef, type ReactNode } from 'react';
import { Icon } from './Icon';

/**
 * نافذة منبثقة: على الجوال تظهر من الأسفل (Bottom sheet)، وعلى الكمبيوتر في وسط الشاشة.
 * Escape أو الضغط خارجها يغلقها، والتركيز يبقى داخلها.
 */
export function Modal({
  title,
  onClose,
  children,
  footer,
  width = 460,
}: {
  title: ReactNode;
  onClose: () => void;
  children: ReactNode;
  footer?: ReactNode;
  width?: number;
}) {
  const panel = useRef<HTMLDivElement>(null);

  useEffect(() => {
    const previous = document.activeElement as HTMLElement | null;
    // React يطبّق autoFocus قبل هذا: لا ننقل التركيز إن كان داخل النافذة أصلاً
    if (!panel.current?.contains(document.activeElement)) {
      panel.current?.querySelector<HTMLElement>('.modal-body input, .modal-body button, .modal-foot button, button')?.focus();
    }
    document.body.style.overflow = 'hidden';
    return () => {
      document.body.style.overflow = '';
      previous?.focus();
    };
  }, []);

  return (
    <div
      className="modal-backdrop"
      onMouseDown={(e) => {
        if (e.target === e.currentTarget) onClose();
      }}
      onKeyDown={(e) => {
        if (e.key === 'Escape') onClose();
      }}
    >
      <div className="modal" role="dialog" aria-modal="true" aria-labelledby="modal-title" ref={panel} style={{ maxWidth: width }}>
        <div className="modal-head">
          <h2 id="modal-title">{title}</h2>
          <button type="button" className="icon-btn" onClick={onClose} aria-label="إغلاق">
            <Icon name="close" size={20} />
          </button>
        </div>
        <div className="modal-body">{children}</div>
        {footer && <div className="modal-foot">{footer}</div>}
      </div>
    </div>
  );
}
