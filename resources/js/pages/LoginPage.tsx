import { useState, type FormEvent } from 'react';
import { useAuth } from '../auth/AuthContext';
import { defaultDeviceName, lastServerUrl } from '../auth/session';
import { Icon, Logo } from '../components/Icon';
import { ApiError, DEFAULT_SERVER_URL } from '../lib/api';

const PRODUCE = ['tomato', 'cucumber', 'orange', 'banana', 'strawberry', 'mint'];

export function LoginPage() {
  const { login } = useAuth();
  const [username, setUsername] = useState('');
  const [password, setPassword] = useState('');
  const [showPassword, setShowPassword] = useState(false);
  const [serverUrl, setServerUrl] = useState(() => lastServerUrl() ?? DEFAULT_SERVER_URL);
  const [deviceName, setDeviceName] = useState(defaultDeviceName);
  const [advanced, setAdvanced] = useState(false);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<ApiError | null>(null);

  async function submit(e: FormEvent) {
    e.preventDefault();
    setBusy(true);
    setError(null);
    try {
      await login({ serverUrl, login: username, password, deviceName });
    } catch (err) {
      setError(err instanceof ApiError ? err : new ApiError('حدث خطأ غير متوقع.'));
      if (err instanceof ApiError && err.isOffline) setAdvanced(true);
    } finally {
      setBusy(false);
    }
  }

  const loginError = error?.field('login');
  const passwordError = error?.field('password');
  const generalError = error && !loginError && !passwordError ? error.message : null;

  return (
    <div className="login">
      <section className="login-hero">
        <div className="brand">
          <Logo size={44} />
          FreshMarket
        </div>
        <h1>كل محلك في شاشة واحدة: البيع، المخزون، والديون.</h1>
        <p>نظام إدارة محل الخضار والفواكه. يعمل على الكمبيوتر والجوال، ويُثبَّت كتطبيق.</p>
        <div className="login-produce" aria-hidden="true">
          {PRODUCE.map((p) => (
            <span key={p}>
              <img src={`/illus/${p}.svg`} alt="" />
            </span>
          ))}
        </div>
      </section>

      <div className="login-panel">
        <form className="card login-card" onSubmit={submit} noValidate>
          <div>
            <h2>تسجيل الدخول</h2>
            <p className="muted" style={{ margin: '4px 0 0', fontSize: 14 }}>
              أدخل اسم المستخدم وكلمة المرور الخاصة بك.
            </p>
          </div>

          {generalError && (
            <div className="alert alert-danger" role="alert">
              <Icon name="alert" size={20} />
              {generalError}
            </div>
          )}

          <div className="field">
            <label htmlFor="login">اسم المستخدم أو الهاتف</label>
            <div className="input-wrap">
              <span className="input-icon">
                <Icon name="user" size={20} />
              </span>
              <input
                id="login"
                className="input"
                autoComplete="username"
                value={username}
                onChange={(e) => setUsername(e.target.value)}
                aria-invalid={!!loginError}
                required
              />
            </div>
            {loginError && <span className="field-error">{loginError}</span>}
          </div>

          <div className="field">
            <label htmlFor="password">كلمة المرور</label>
            <div className="input-wrap">
              <span className="input-icon">
                <Icon name="lock" size={20} />
              </span>
              <input
                id="password"
                className="input has-action"
                type={showPassword ? 'text' : 'password'}
                autoComplete="current-password"
                value={password}
                onChange={(e) => setPassword(e.target.value)}
                aria-invalid={!!passwordError}
                required
              />
              <button
                type="button"
                className="input-action"
                onClick={() => setShowPassword((v) => !v)}
                aria-label={showPassword ? 'إخفاء كلمة المرور' : 'إظهار كلمة المرور'}
              >
                <Icon name={showPassword ? 'eyeOff' : 'eye'} size={20} />
              </button>
            </div>
            {passwordError && <span className="field-error">{passwordError}</span>}
          </div>

          <button type="button" className="advanced-toggle" onClick={() => setAdvanced((v) => !v)} aria-expanded={advanced}>
            <Icon name="server" size={16} />
            إعدادات الاتصال
          </button>

          {advanced && (
            <>
              <div className="field">
                <label htmlFor="server">عنوان الخادم</label>
                <div className="input-wrap">
                  <span className="input-icon">
                    <Icon name="server" size={20} />
                  </span>
                  <input
                    id="server"
                    className="input num"
                    dir="ltr"
                    style={{ textAlign: 'right' }}
                    value={serverUrl}
                    onChange={(e) => setServerUrl(e.target.value)}
                    placeholder="https://api.example.com"
                  />
                </div>
              </div>
              <div className="field">
                <label htmlFor="device">اسم هذا الجهاز</label>
                <div className="input-wrap">
                  <span className="input-icon">
                    <Icon name="device" size={20} />
                  </span>
                  <input id="device" className="input" value={deviceName} onChange={(e) => setDeviceName(e.target.value)} />
                </div>
              </div>
            </>
          )}

          <button type="submit" className="btn btn-accent btn-lg btn-block" disabled={busy || !username || !password}>
            {busy ? <span className="spinner" aria-label="جارٍ الدخول" /> : 'دخول'}
            {!busy && <Icon name="arrowLeft" size={20} />}
          </button>
        </form>
      </div>
    </div>
  );
}
