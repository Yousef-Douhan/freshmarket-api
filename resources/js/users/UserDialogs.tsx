import { useState, type ReactNode } from 'react';
import { useSession } from '../auth/AuthContext';
import { Icon } from '../components/Icon';
import { Modal } from '../components/Modal';
import { ApiError } from '../lib/api';
import { westernDigits } from '../lib/money';
import { ROLE_HINT, ROLE_LABEL, type ManagedUser, type RoleName } from './types';

const ROLES: RoleName[] = ['cashier', 'inventory_manager', 'admin'];

/** إضافة مستخدم أو تعديله. كلمة المرور تُطلب عند الإضافة فقط، وتغييرها من نافذة مستقلة. */
export function UserFormDialog({ user, onClose, onSaved }: { user?: ManagedUser; onClose: () => void; onSaved: (u: ManagedUser) => void }) {
  const { api } = useSession();
  const [name, setName] = useState(user?.name ?? '');
  const [username, setUsername] = useState(user?.username ?? '');
  const [phone, setPhone] = useState(user?.phone ?? '');
  const [role, setRole] = useState<RoleName>(user?.role ?? 'cashier');
  const [active, setActive] = useState(user?.is_active ?? true);
  const [password, setPassword] = useState('');
  const [confirm, setConfirm] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<ApiError | null>(null);

  const mismatch = !user && confirm !== '' && password !== confirm;
  const ready = name.trim() && username.trim().length >= 3 && (user || (password.length >= 8 && password === confirm));

  async function submit() {
    setBusy(true);
    setError(null);
    const body: Record<string, unknown> = {
      name: name.trim(),
      username: username.trim(),
      phone: westernDigits(phone).replace(/[\s-]/g, '') || null,
      role,
      is_active: active,
    };
    try {
      const res = user
        ? await api.patch<{ data: ManagedUser }>(`/users/${user.id}`, body)
        : await api.post<{ data: ManagedUser }>('/users', { ...body, password, password_confirmation: confirm });
      onSaved(res.data);
    } catch (e) {
      setError(e instanceof ApiError ? e : new ApiError('تعذر حفظ المستخدم.'));
    } finally {
      setBusy(false);
    }
  }

  return (
    <Modal
      title={user ? 'تعديل المستخدم' : 'مستخدم جديد'}
      onClose={onClose}
      footer={
        <button type="button" className="btn btn-primary btn-lg btn-block" disabled={busy || !ready} onClick={() => void submit()}>
          {busy ? <span className="spinner" /> : 'حفظ'}
        </button>
      }
    >
      <div className="form-stack">
        <Field label="الاسم" error={error?.field('name')}>
          <input className="input plain" value={name} onChange={(e) => setName(e.target.value)} autoFocus />
        </Field>
        <div className="two-cols">
          <Field label="اسم المستخدم" hint="للدخول، بالإنجليزي" error={error?.field('username')}>
            <input className="input plain" dir="ltr" autoCapitalize="none" autoComplete="off" value={username} onChange={(e) => setUsername(e.target.value)} />
          </Field>
          <Field label="رقم الهاتف" hint="اختياري، يصلح للدخول" error={error?.field('phone')}>
            <input className="input plain num" dir="ltr" inputMode="tel" value={phone} onChange={(e) => setPhone(e.target.value)} placeholder="0599123456" />
          </Field>
        </div>

        <fieldset className="radio-cards">
          <legend>الدور</legend>
          {ROLES.map((r) => (
            <label key={r} className={`${role === r ? 'on' : ''}${user?.is_me ? ' disabled' : ''}`}>
              <input type="radio" name="role" checked={role === r} disabled={user?.is_me} onChange={() => setRole(r)} />
              <strong>{ROLE_LABEL[r]}</strong>
              <small>{ROLE_HINT[r]}</small>
            </label>
          ))}
        </fieldset>
        {error?.field('role') && <span className="field-error">{error.field('role')}</span>}

        {!user && (
          <div className="two-cols">
            <Field label="كلمة المرور" hint="8 أحرف على الأقل" error={error?.field('password')}>
              <input className="input plain" type="password" dir="ltr" autoComplete="new-password" value={password} onChange={(e) => setPassword(e.target.value)} />
            </Field>
            <Field label="تأكيد كلمة المرور" error={mismatch ? 'غير متطابقة' : undefined}>
              <input className="input plain" type="password" dir="ltr" autoComplete="new-password" value={confirm} onChange={(e) => setConfirm(e.target.value)} />
            </Field>
          </div>
        )}

        {!user?.is_me && (
          <label className="switch">
            <input type="checkbox" checked={active} onChange={(e) => setActive(e.target.checked)} />
            <span>الحساب فعّال {user && !active && '· سيخرج من كل الأجهزة فوراً'}</span>
          </label>
        )}

        {error && Object.keys(error.fieldErrors).length === 0 && (
          <div className="alert alert-danger" role="alert">
            <Icon name="alert" size={18} />
            {error.isOffline ? 'إدارة المستخدمين تحتاج اتصالاً بالخادم.' : error.message}
          </div>
        )}
      </div>
    </Modal>
  );
}

/** كلمة مرور جديدة يضعها المدير. المستخدم يخرج من كل أجهزته ويدخل بالكلمة الجديدة. */
export function PasswordDialog({ user, onClose, onDone }: { user: ManagedUser; onClose: () => void; onDone: () => void }) {
  const { api } = useSession();
  const [password, setPassword] = useState('');
  const [confirm, setConfirm] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<ApiError | null>(null);

  async function submit() {
    setBusy(true);
    setError(null);
    try {
      await api.put(`/users/${user.id}/password`, { password, password_confirmation: confirm });
      onDone();
    } catch (e) {
      setError(e instanceof ApiError ? e : new ApiError('تعذر تغيير كلمة المرور.'));
    } finally {
      setBusy(false);
    }
  }

  return (
    <Modal
      title={`كلمة مرور جديدة · ${user.name}`}
      onClose={onClose}
      footer={
        <button
          type="button"
          className="btn btn-primary btn-lg btn-block"
          disabled={busy || password.length < 8 || password !== confirm}
          onClick={() => void submit()}
        >
          {busy ? <span className="spinner" /> : 'تغيير كلمة المرور'}
        </button>
      }
    >
      <div className="form-stack">
        <div className="alert alert-warning">
          <Icon name="alert" size={20} />
          <span>{user.is_me ? 'ستبقى داخلاً على هذا الجهاز، وتخرج من أجهزتك الأخرى.' : 'سيخرج المستخدم من كل أجهزته ويدخل بالكلمة الجديدة.'}</span>
        </div>
        <Field label="كلمة المرور الجديدة" hint="8 أحرف على الأقل" error={error?.field('password')}>
          <input className="input plain" type="password" dir="ltr" autoComplete="new-password" value={password} onChange={(e) => setPassword(e.target.value)} autoFocus />
        </Field>
        <Field label="تأكيد كلمة المرور" error={confirm !== '' && password !== confirm ? 'غير متطابقة' : undefined}>
          <input className="input plain" type="password" dir="ltr" autoComplete="new-password" value={confirm} onChange={(e) => setConfirm(e.target.value)} />
        </Field>
        {error && !error.field('password') && (
          <div className="alert alert-danger" role="alert">
            <Icon name="alert" size={18} />
            {error.message}
          </div>
        )}
      </div>
    </Modal>
  );
}

function Field({ label, hint, error, children }: { label: string; hint?: string; error?: string; children: ReactNode }) {
  return (
    <div className="field">
      <label>
        {label}
        {hint && <small className="muted"> · {hint}</small>}
      </label>
      {children}
      {error && <span className="field-error">{error}</span>}
    </div>
  );
}
