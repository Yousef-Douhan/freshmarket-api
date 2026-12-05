import { useCallback, useEffect, useState } from 'react';
import { Navigate } from 'react-router';
import { useSession } from '../auth/AuthContext';
import { can } from '../auth/session';
import { Icon } from '../components/Icon';
import { Modal } from '../components/Modal';
import { ApiError } from '../lib/api';
import { dateTime } from '../lib/dates';
import { PasswordDialog, UserFormDialog } from '../users/UserDialogs';
import { ROLE_LABEL, type ManagedDevice, type ManagedUser, type RoleInfo } from '../users/types';

type Tab = 'users' | 'devices' | 'roles';

const ago = (iso: string | null) => (iso ? dateTime(new Date(iso)) : '—');

/** المستخدمون والأجهزة والأدوار: للمدير فقط (users.manage). كلها تحتاج اتصالاً بالخادم. */
export function UsersPage() {
  const { api, session } = useSession();
  const allowed = can(session.user, 'users.manage');
  const [tab, setTab] = useState<Tab>('users');
  const [users, setUsers] = useState<ManagedUser[]>([]);
  const [devices, setDevices] = useState<ManagedDevice[]>([]);
  const [roles, setRoles] = useState<RoleInfo[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<ApiError | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
  const [editing, setEditing] = useState<ManagedUser | 'new' | null>(null);
  const [passwordFor, setPasswordFor] = useState<ManagedUser | null>(null);
  const [revoking, setRevoking] = useState<ManagedDevice | null>(null);
  const [busyDevice, setBusyDevice] = useState<number | null>(null);

  const load = useCallback(async () => {
    setLoading(true);
    setError(null);
    try {
      const [u, d, r] = await Promise.all([
        api.get<{ data: ManagedUser[] }>('/users'),
        api.get<{ data: ManagedDevice[] }>('/devices'),
        api.get<{ data: RoleInfo[] }>('/roles'),
      ]);
      setUsers(u.data);
      setDevices(d.data);
      setRoles(r.data);
    } catch (e) {
      setError(e instanceof ApiError ? e : new ApiError('تعذر التحميل.'));
    } finally {
      setLoading(false);
    }
  }, [api]);

  useEffect(() => {
    if (allowed) void load();
  }, [allowed, load]);

  if (!allowed) return <Navigate to="/more" replace />;

  async function deviceAction(device: ManagedDevice, action: 'revoke' | 'restore') {
    setBusyDevice(device.id);
    setError(null);
    try {
      const res = await api.post<{ data: ManagedDevice }>(`/devices/${device.id}/${action}`);
      setDevices((list) => list.map((d) => (d.id === device.id ? res.data : d)));
      setNotice(action === 'revoke' ? `أُوقف الجهاز ${device.code}. أي جلسة عليه انتهت الآن.` : `أُعيد تفعيل الجهاز ${device.code}. يحتاج تسجيل دخول من جديد.`);
    } catch (e) {
      setError(e instanceof ApiError ? e : new ApiError('تعذر تنفيذ العملية.'));
    } finally {
      setBusyDevice(null);
      setRevoking(null);
    }
  }

  const activeUsers = users.filter((u) => u.is_active).length;
  const activeDevices = devices.filter((d) => !d.revoked_at).length;

  return (
    <>
      <div className="page-head">
        <div>
          <h1>المستخدمون والأجهزة</h1>
          <p>
            {activeUsers} مستخدم فعّال · {activeDevices} جهاز فعّال
          </p>
        </div>
        <div className="actions">
          <button type="button" className="btn btn-accent" onClick={() => setEditing('new')}>
            <Icon name="plus" size={18} />
            مستخدم جديد
          </button>
        </div>
      </div>

      <div className="segmented tabs" role="tablist">
        <button type="button" role="tab" aria-selected={tab === 'users'} className={tab === 'users' ? 'on' : ''} onClick={() => setTab('users')}>
          المستخدمون <small className="num">{users.length}</small>
        </button>
        <button type="button" role="tab" aria-selected={tab === 'devices'} className={tab === 'devices' ? 'on' : ''} onClick={() => setTab('devices')}>
          الأجهزة <small className="num">{devices.length}</small>
        </button>
        <button type="button" role="tab" aria-selected={tab === 'roles'} className={tab === 'roles' ? 'on' : ''} onClick={() => setTab('roles')}>
          الصلاحيات
        </button>
      </div>

      {notice && (
        <div className="alert ok-alert" role="status" style={{ marginBottom: 12 }}>
          <Icon name="shield" size={20} />
          {notice}
        </div>
      )}
      {error && (
        <div className="alert alert-warning" role="alert" style={{ marginBottom: 12 }}>
          <Icon name={error.isOffline ? 'cloudOff' : 'alert'} size={20} />
          {error.isOffline ? 'إدارة المستخدمين تحتاج اتصالاً بالخادم.' : error.message}
        </div>
      )}

      {loading && users.length === 0 && <div className="skeleton" style={{ height: 280 }} />}

      {tab === 'users' && users.length > 0 && (
        <div className="card table-card">
          <table className="table">
            <thead>
              <tr>
                <th>الاسم</th>
                <th>اسم المستخدم</th>
                <th>الدور</th>
                <th>آخر دخول</th>
                <th>الحالة</th>
                <th />
              </tr>
            </thead>
            <tbody>
              {users.map((u) => (
                <tr key={u.id} className={u.is_active ? undefined : 'voided'}>
                  <td data-label="الاسم">
                    <strong>{u.name}</strong>
                    {u.is_me && <span className="tag muted">أنت</span>}
                  </td>
                  <td data-label="اسم المستخدم" dir="ltr" className="muted">
                    {u.username}
                  </td>
                  <td data-label="الدور">{u.role ? ROLE_LABEL[u.role] : '—'}</td>
                  <td data-label="آخر دخول" className="muted">
                    {ago(u.last_login_at)}
                  </td>
                  <td data-label="الحالة">
                    <span className={`tag ${u.is_active ? 'ok' : 'muted'}`}>{u.is_active ? 'فعّال' : 'موقوف'}</span>
                  </td>
                  <td className="row-actions">
                    <button type="button" className="btn btn-ghost btn-sm" onClick={() => setEditing(u)}>
                      تعديل
                    </button>
                    <button type="button" className="btn btn-ghost btn-sm" onClick={() => setPasswordFor(u)}>
                      <Icon name="lock" size={16} />
                      كلمة المرور
                    </button>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}

      {tab === 'devices' && (
        <>
          <p className="muted" style={{ marginTop: 0 }}>
            كل جهاز يأخذ كوداً ثابتاً يدخل في أرقام فواتيره. أوقف أي جهاز ضاع أو سُرق: تنتهي جلسته فوراً ولا يستطيع أحد الدخول منه.
          </p>
          <div className="card table-card">
            <table className="table">
              <thead>
                <tr>
                  <th>الكود</th>
                  <th>الجهاز</th>
                  <th>آخر مستخدم</th>
                  <th>آخر مزامنة</th>
                  <th>الحالة</th>
                  <th />
                </tr>
              </thead>
              <tbody>
                {devices.map((d) => {
                  const lastSync = [d.last_push_at, d.last_pull_at].filter(Boolean).sort().pop() ?? null;
                  return (
                    <tr key={d.id} className={d.revoked_at ? 'voided' : undefined}>
                      <td data-label="الكود" className="num strong">
                        {d.code}
                      </td>
                      <td data-label="الجهاز">
                        {d.name}
                        {d.is_current && <span className="tag ok">هذا الجهاز</span>}
                      </td>
                      <td data-label="آخر مستخدم">{d.user?.name ?? '—'}</td>
                      <td data-label="آخر مزامنة" className="muted">
                        {ago(lastSync)}
                      </td>
                      <td data-label="الحالة">
                        <span className={`tag ${d.revoked_at ? 'danger' : 'ok'}`}>{d.revoked_at ? 'موقوف' : 'فعّال'}</span>
                      </td>
                      <td className="row-actions">
                        {d.revoked_at ? (
                          <button type="button" className="btn btn-ghost btn-sm" disabled={busyDevice === d.id} onClick={() => void deviceAction(d, 'restore')}>
                            {busyDevice === d.id ? <span className="spinner" /> : 'إعادة تفعيل'}
                          </button>
                        ) : (
                          !d.is_current && (
                            <button type="button" className="btn btn-ghost btn-sm danger" disabled={busyDevice === d.id} onClick={() => setRevoking(d)}>
                              إيقاف
                            </button>
                          )
                        )}
                      </td>
                    </tr>
                  );
                })}
              </tbody>
            </table>
          </div>
        </>
      )}

      {tab === 'roles' && (
        <div className="roles-grid">
          {roles.map((r) => (
            <section key={r.name} className="card panel">
              <div className="panel-head">
                <h2>{r.label}</h2>
                <span className="tag muted num">{r.permissions.length}</span>
              </div>
              <ul className="perm-list">
                {r.permissions.map((p) => (
                  <li key={p.name}>
                    <Icon name="shield" size={16} />
                    {p.label}
                  </li>
                ))}
              </ul>
            </section>
          ))}
        </div>
      )}

      {editing && (
        <UserFormDialog
          user={editing === 'new' ? undefined : editing}
          onClose={() => setEditing(null)}
          onSaved={(saved) => {
            setUsers((list) => (list.some((u) => u.id === saved.id) ? list.map((u) => (u.id === saved.id ? saved : u)) : [...list, saved]));
            setNotice(editing === 'new' ? `أُضيف ${saved.name}. يدخل باسم المستخدم ${saved.username}.` : `حُفظ ${saved.name}.`);
            setEditing(null);
          }}
        />
      )}

      {passwordFor && (
        <PasswordDialog
          user={passwordFor}
          onClose={() => setPasswordFor(null)}
          onDone={() => {
            setNotice(`تغيّرت كلمة مرور ${passwordFor.name}.`);
            setPasswordFor(null);
          }}
        />
      )}

      {revoking && (
        <Modal
          title={`إيقاف الجهاز ${revoking.code}`}
          onClose={() => setRevoking(null)}
          footer={
            <button type="button" className="btn btn-lg btn-block btn-danger" disabled={busyDevice !== null} onClick={() => void deviceAction(revoking, 'revoke')}>
              {busyDevice !== null ? <span className="spinner" /> : 'نعم، أوقف الجهاز'}
            </button>
          }
        >
          <div className="form-stack">
            <div className="alert alert-warning">
              <Icon name="alert" size={20} />
              <span>
                سيخرج «{revoking.name}» فوراً ولن يستطيع أحد الدخول منه. أي فواتير لم تُرفع من هذا الجهاز بعد لن تصل للخادم.
              </span>
            </div>
            <p className="muted" style={{ margin: 0 }}>
              يمكنك إعادة تفعيله لاحقاً إن وُجد.
            </p>
          </div>
        </Modal>
      )}
    </>
  );
}
