import { Icon } from '../components/Icon';
import { useSync } from './SyncContext';

/** حالة المزامنة في سطر واحد، والضغط عليها يزامن فوراً. */
export function SyncPill() {
  const sync = useSync();
  const state = sync.running ? 'busy' : sync.online === false ? 'off' : sync.error ? 'warn' : 'ok';
  const label = { busy: 'مزامنة…', off: 'دون اتصال', warn: 'تعذرت المزامنة', ok: 'متزامن' }[state];

  return (
    <button
      type="button"
      className={`sync-pill ${state}`}
      onClick={() => void sync.syncNow()}
      disabled={sync.running}
      title={sync.error ?? (sync.lastSyncAt ? `آخر مزامنة ${sync.lastSyncAt.toLocaleTimeString('ar-u-nu-latn')}` : undefined)}
    >
      <Icon name={state === 'off' ? 'cloudOff' : state === 'busy' ? 'refresh' : 'cloud'} size={16} strokeWidth={2} className={state === 'busy' ? 'spin' : undefined} />
      {label}
      {sync.pending > 0 && <span className="num count">{sync.pending} بانتظار الرفع</span>}
      {sync.rejected > 0 && <span className="num count danger">{sync.rejected} مرفوضة</span>}
    </button>
  );
}
