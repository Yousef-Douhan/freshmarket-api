import { useCallback, useEffect, useState } from 'react';
import { useSession } from '../auth/AuthContext';
import { can } from '../auth/session';
import { ExpenseDialog } from '../cash/ExpenseDialog';
import { CloseShiftDialog, OpenShiftDialog } from '../cash/ShiftDialogs';
import { MOVEMENT_LABEL, type CashAccount, type Expense, type Shift } from '../cash/types';
import { Icon } from '../components/Icon';
import { Modal } from '../components/Modal';
import { ApiError } from '../lib/api';
import { dateTime } from '../lib/dates';
import { formatMoney, parse, ZERO } from '../lib/money';
import { useSync } from '../sync/SyncContext';

const today = () => new Date().toLocaleDateString('en-CA');

/**
 * الصندوق: وردية هذا الجهاز (فتح، ملخص الحركات، إغلاق بالعدّ)، ومصروفات اليوم،
 * وأرصدة الحسابات للمدير.
 */
export function CashPage() {
  const { api, session } = useSession();
  const sync = useSync();
  const user = session.user;
  const [shift, setShift] = useState<Shift | null | undefined>(undefined);
  const [expenses, setExpenses] = useState<Expense[]>([]);
  const [accounts, setAccounts] = useState<CashAccount[] | null>(null);
  const [error, setError] = useState<ApiError | null>(null);
  const [dialog, setDialog] = useState<'open' | 'close' | 'expense' | null>(null);
  const [closed, setClosed] = useState<Shift | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
  const [voiding, setVoiding] = useState<Expense | null>(null);

  const load = useCallback(async () => {
    setError(null);
    try {
      const [current, exp, acc] = await Promise.all([
        can(user, 'cash.shift') ? api.get<{ data: Shift | null }>('/cash-shifts/current') : Promise.resolve({ data: null }),
        can(user, 'expenses.create') || can(user, 'cash.manage')
          ? api.get<{ data: Expense[] }>('/expenses', { from: today(), to: today() })
          : Promise.resolve({ data: [] as Expense[] }),
        can(user, 'cash.manage') ? api.get<{ data: CashAccount[] }>('/cash-accounts').catch(() => ({ data: null })) : Promise.resolve({ data: null }),
      ]);
      setShift(current.data);
      setExpenses(exp.data);
      setAccounts(acc.data);
    } catch (e) {
      setError(e instanceof ApiError ? e : new ApiError('تعذر تحميل الصندوق.'));
      setShift((s) => (s === undefined ? null : s));
    }
  }, [api, user]);

  useEffect(() => {
    void load();
  }, [load, sync.lastSyncAt]);

  const summary = shift?.summary;
  const expensesTotal = expenses.filter((e) => e.status === 'posted').reduce((s, e) => s.add(parse(e.amount)), ZERO);

  return (
    <>
      <div className="page-head">
        <div>
          <h1>الصندوق</h1>
          <p>{shift ? `وردية مفتوحة منذ ${dateTime(new Date(shift.opened_at))}` : 'لا توجد وردية مفتوحة على هذا الجهاز'}</p>
        </div>
        <div className="actions">
          {can(user, 'expenses.create') && (
            <button type="button" className="btn btn-ghost" onClick={() => setDialog('expense')}>
              <Icon name="plus" size={18} />
              مصروف
            </button>
          )}
          {can(user, 'cash.shift') && shift === null && (
            <button type="button" className="btn btn-accent" onClick={() => setDialog('open')}>
              <Icon name="wallet" size={18} />
              فتح وردية
            </button>
          )}
          {can(user, 'cash.shift') && shift && (
            <button type="button" className="btn btn-primary" onClick={() => setDialog('close')}>
              <Icon name="lock" size={18} />
              إغلاق الوردية
            </button>
          )}
        </div>
      </div>

      {notice && (
        <div className="alert alert-warning" style={{ marginBottom: 14 }}>
          <Icon name="cloudOff" size={20} />
          {notice}
        </div>
      )}
      {error && (
        <div className="alert alert-warning" role="alert" style={{ marginBottom: 14 }}>
          <Icon name={error.isOffline ? 'cloudOff' : 'alert'} size={20} />
          {error.isOffline ? 'الصندوق يحتاج اتصالاً بالخادم. البيع يستمر دون اتصال، والمصروفات تُحفظ على الجهاز.' : error.message}
        </div>
      )}

      <div className="dash">
        {shift === undefined && !error ? (
          <div className="skeleton span-8" style={{ height: 220 }} />
        ) : shift && summary ? (
          <section className="hero span-8" aria-label="الوردية الحالية">
            <div className="label">المتوقع في الدرج الآن</div>
            <div className="value num">
              {formatMoney(summary.expected_amount, { currency: null })}
              <small>₪</small>
            </div>
            <div className="chips">
              <span className="chip">
                الفتح <span className="num">{formatMoney(summary.opening_amount)}</span>
              </span>
              <span className="chip up">
                <Icon name="trendUp" size={16} />
                داخل <span className="num">{formatMoney(summary.total_in)}</span>
              </span>
              <span className="chip down">
                <Icon name="trendDown" size={16} />
                خارج <span className="num">{formatMoney(summary.total_out)}</span>
              </span>
            </div>
          </section>
        ) : (
          <section className="card panel span-8 empty-shift">
            <div className="art">
              <Icon name="wallet" size={30} />
            </div>
            <div>
              <h2>الوردية مغلقة</h2>
              <p className="muted" style={{ margin: '4px 0 0' }}>
                افتح وردية في بداية الدوام بعدّ النقد في الدرج، وأغلقها آخر اليوم. البيع يعمل في الحالتين، لكن متابعة النقد تحتاج الوردية.
              </p>
            </div>
          </section>
        )}

        <section className="card panel span-4" aria-label="حركات الوردية">
          <div className="panel-head">
            <h2>حركات الوردية</h2>
          </div>
          {summary && summary.by_type.length > 0 ? (
            summary.by_type.map((row) => (
              <div className="list-row" key={`${row.type}-${row.direction}`}>
                <span className={`lead ${row.direction === 'in' ? 'in' : 'out'}`}>
                  <Icon name={row.direction === 'in' ? 'trendUp' : 'trendDown'} size={18} />
                </span>
                <div className="grow">
                  <div className="title">{MOVEMENT_LABEL[row.type] ?? row.type}</div>
                  <div className="sub">{row.movements} حركة</div>
                </div>
                <strong className={`num ${row.direction === 'in' ? 'credit' : 'debt'}`}>
                  {row.direction === 'in' ? '+' : '−'} {formatMoney(row.total)}
                </strong>
              </div>
            ))
          ) : (
            <p className="muted" style={{ margin: 0 }}>
              لا حركات بعد.
            </p>
          )}
        </section>

        <section className="card panel span-8" aria-label="مصروفات اليوم">
          <div className="panel-head">
            <h2>مصروفات اليوم</h2>
            <strong className="num debt">{formatMoney(expensesTotal)}</strong>
          </div>
          {expenses.length === 0 ? (
            <p className="muted" style={{ margin: 0 }}>
              لا مصروفات اليوم.
            </p>
          ) : (
            expenses.map((e) => (
              <div className={`list-row${e.status === 'voided' ? ' voided-row' : ''}`} key={e.id}>
                <span className="lead" style={{ background: 'var(--accent-soft)', color: 'var(--accent)' }}>
                  <Icon name="receipt" size={18} />
                </span>
                <div className="grow">
                  <div className="title">
                    {e.category_name_ar}
                    {e.status === 'voided' && <span className="tag muted">ملغى</span>}
                  </div>
                  <div className="sub">
                    {[e.description, e.payment_method_name_ar, e.created_by].filter(Boolean).join(' · ')}
                    {e.receipt_image_url && (
                      <>
                        {' · '}
                        <a href={e.receipt_image_url} target="_blank" rel="noreferrer">
                          صورة الإيصال
                        </a>
                      </>
                    )}
                  </div>
                </div>
                <strong className="num">{formatMoney(e.amount)}</strong>
                {can(user, 'cash.manage') && e.status === 'posted' && (
                  <button type="button" className="line-remove" onClick={() => setVoiding(e)} aria-label="إلغاء المصروف">
                    <Icon name="close" size={18} />
                  </button>
                )}
              </div>
            ))
          )}
        </section>

        {accounts && (
          <section className="card panel span-4" aria-label="الحسابات">
            <div className="panel-head">
              <h2>أرصدة الحسابات</h2>
            </div>
            {accounts
              .filter((a) => a.is_active)
              .map((a) => (
                <div className="list-row" key={a.id}>
                  <span className="lead" style={{ background: 'var(--primary-soft)', color: 'var(--primary)' }}>
                    <Icon name="wallet" size={18} />
                  </span>
                  <div className="grow">
                    <div className="title">{a.name_ar}</div>
                  </div>
                  <strong className="num">{formatMoney(a.balance)}</strong>
                </div>
              ))}
          </section>
        )}
      </div>

      {dialog === 'open' && (
        <OpenShiftDialog
          onClose={() => setDialog(null)}
          onDone={() => {
            setDialog(null);
            void load();
          }}
        />
      )}
      {dialog === 'close' && shift && (
        <CloseShiftDialog
          shift={shift}
          onClose={() => setDialog(null)}
          onDone={(s) => {
            setDialog(null);
            setClosed(s);
            void load();
          }}
        />
      )}
      {dialog === 'expense' && (
        <ExpenseDialog
          onClose={() => setDialog(null)}
          onDone={(offline) => {
            setDialog(null);
            setNotice(offline ? 'سُجّل المصروف على الجهاز دون اتصال، ويُرفع للخادم تلقائياً.' : null);
            if (!offline) void load();
          }}
        />
      )}
      {closed && <ClosedDialog shift={closed} onClose={() => setClosed(null)} />}
      {voiding && (
        <VoidExpenseDialog
          expense={voiding}
          onClose={() => setVoiding(null)}
          onDone={() => {
            setVoiding(null);
            void load();
          }}
        />
      )}
    </>
  );
}

function ClosedDialog({ shift, onClose }: { shift: Shift; onClose: () => void }) {
  const diff = parse(shift.difference);
  return (
    <Modal
      title="أُغلقت الوردية"
      onClose={onClose}
      width={400}
      footer={
        <button type="button" className="btn btn-primary btn-lg btn-block" onClick={onClose} autoFocus>
          تم
        </button>
      }
    >
      <div className="saved">
        <div className="saved-check">
          <Icon name="lock" size={30} />
        </div>
        <dl>
          <div>
            <dt>المتوقع</dt>
            <dd className="num">{formatMoney(shift.expected_amount ?? '0')}</dd>
          </div>
          <div>
            <dt>المعدود</dt>
            <dd className="num">{formatMoney(shift.counted_amount ?? '0')}</dd>
          </div>
          <div className={`big${diff.lt(ZERO) ? ' warn' : ''}`}>
            <dt>{diff.isZero() ? 'مطابق' : diff.gt(ZERO) ? 'زيادة' : 'عجز'}</dt>
            <dd className="num">{formatMoney(diff.abs())}</dd>
          </div>
        </dl>
      </div>
    </Modal>
  );
}

function VoidExpenseDialog({ expense, onClose, onDone }: { expense: Expense; onClose: () => void; onDone: () => void }) {
  const { api } = useSession();
  const [reason, setReason] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);

  async function submit() {
    setBusy(true);
    setError(null);
    try {
      await api.post(`/expenses/${expense.id}/void`, { reason: reason.trim() });
      onDone();
    } catch (e) {
      setError(e instanceof ApiError ? e.message : 'تعذر الإلغاء.');
    } finally {
      setBusy(false);
    }
  }

  return (
    <Modal
      title="إلغاء المصروف"
      onClose={onClose}
      footer={
        <button type="button" className="btn btn-danger btn-lg btn-block" disabled={busy || reason.trim().length < 3} onClick={() => void submit()}>
          {busy ? <span className="spinner" /> : 'تأكيد الإلغاء'}
        </button>
      }
    >
      <div className="form-stack">
        <div className="balance-strip">
          <span>{expense.category_name_ar}</span>
          <strong className="num">{formatMoney(expense.amount)}</strong>
        </div>
        <div className="field">
          <label htmlFor="exp-void">سبب الإلغاء</label>
          <input id="exp-void" className="input plain" value={reason} onChange={(e) => setReason(e.target.value)} autoFocus />
        </div>
        <p className="muted small" style={{ margin: 0 }}>
          يعود المبلغ للحساب الذي دُفع منه.
        </p>
        {error && (
          <div className="alert alert-danger" role="alert">
            <Icon name="alert" size={18} />
            {error}
          </div>
        )}
      </div>
    </Modal>
  );
}
