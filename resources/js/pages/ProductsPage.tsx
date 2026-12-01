import { useCallback, useEffect, useState } from 'react';
import { Link, useNavigate } from 'react-router';
import { useSession } from '../auth/AuthContext';
import { can } from '../auth/session';
import { Icon } from '../components/Icon';
import { useCategories } from '../pos/catalog';
import type { ProductRow } from '../products/types';
import { ApiError } from '../lib/api';
import { illustrationUrl, tintFor } from '../lib/illustrations';
import { formatMoney, formatQty } from '../lib/money';
import { UNIT_SHORT } from '../invoices/types';

type Active = 'all' | 'active' | 'inactive';

/** المنتجات: بحث وتصفية بالفئة والحالة، وإضافة منتج جديد. */
export function ProductsPage() {
  const { api, session } = useSession();
  const navigate = useNavigate();
  const categories = useCategories();
  const [search, setSearch] = useState('');
  const [categoryId, setCategoryId] = useState<number | null>(null);
  const [active, setActive] = useState<Active>('all');
  const [rows, setRows] = useState<ProductRow[]>([]);
  const [total, setTotal] = useState(0);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<ApiError | null>(null);

  const load = useCallback(async () => {
    setLoading(true);
    setError(null);
    try {
      const body = await api.get<{ data: ProductRow[]; meta: { total: number } }>('/products', {
        search: search.trim() || undefined,
        category_id: categoryId ?? undefined,
        active: active === 'all' ? undefined : active === 'active' ? 1 : 0,
        per_page: 200,
      });
      setRows(body.data);
      setTotal(body.meta.total);
    } catch (e) {
      setError(e instanceof ApiError ? e : new ApiError('تعذر تحميل المنتجات.'));
    } finally {
      setLoading(false);
    }
  }, [api, search, categoryId, active]);

  useEffect(() => {
    const t = setTimeout(() => void load(), search ? 300 : 0);
    return () => clearTimeout(t);
  }, [load, search]);

  return (
    <>
      <div className="page-head">
        <div>
          <h1>المنتجات</h1>
          <p>{total} منتج</p>
        </div>
        <div className="actions">
          {can(session.user, 'prices.update') && (
            <Link to="/prices" className="btn btn-ghost">
              <Icon name="tag" size={18} />
              أسعار اليوم
            </Link>
          )}
          {can(session.user, 'products.manage') && (
            <Link to="/products/new" className="btn btn-accent">
              <Icon name="plus" size={18} />
              منتج جديد
            </Link>
          )}
        </div>
      </div>

      <div className="card filters">
        <div className="input-wrap grow">
          <span className="input-icon">
            <Icon name="search" size={20} />
          </span>
          <input className="input" placeholder="الاسم أو الرمز أو الباركود" value={search} onChange={(e) => setSearch(e.target.value)} aria-label="بحث" />
        </div>
        <select className="input select" style={{ flex: '0 1 180px', height: 46 }} value={active} onChange={(e) => setActive(e.target.value as Active)} aria-label="الحالة">
          <option value="all">كل الحالات</option>
          <option value="active">النشطة</option>
          <option value="inactive">الموقوفة</option>
        </select>
      </div>

      <div className="chips-row" role="tablist" aria-label="الفئات">
        <button type="button" role="tab" aria-selected={categoryId === null} className={categoryId === null ? 'on' : ''} onClick={() => setCategoryId(null)}>
          الكل
        </button>
        {categories.map((c) => (
          <button key={c.id} type="button" role="tab" aria-selected={categoryId === c.id} className={categoryId === c.id ? 'on' : ''} onClick={() => setCategoryId(c.id)}>
            {c.name_ar}
          </button>
        ))}
      </div>

      {error && (
        <div className="alert alert-warning" role="alert" style={{ marginBottom: 12 }}>
          <Icon name={error.isOffline ? 'cloudOff' : 'alert'} size={20} />
          {error.isOffline ? 'إدارة المنتجات تحتاج اتصالاً بالخادم.' : error.message}
        </div>
      )}

      {loading && rows.length === 0 ? (
        <div className="skeleton" style={{ height: 300 }} />
      ) : rows.length === 0 && !error ? (
        <div className="card empty">
          <div className="art">
            <Icon name="grid" size={30} />
          </div>
          <h2>لا منتجات</h2>
        </div>
      ) : (
        rows.length > 0 && (
          <div className={`card table-card${loading ? ' dim' : ''}`}>
            <table className="table">
              <thead>
                <tr>
                  <th>المنتج</th>
                  <th>الفئة</th>
                  <th>الوحدات وأسعار البيع</th>
                  <th className="end">حد التنبيه</th>
                  <th>الحالة</th>
                </tr>
              </thead>
              <tbody>
                {rows.map((p) => (
                  <tr key={p.id} className="clickable" onClick={() => navigate(`/products/${p.id}`)}>
                    <td data-label="المنتج">
                      <span className="product-cell">
                        <span className="thumb" style={{ background: tintFor(p.name_ar) }}>
                          <img src={p.image_url ?? illustrationUrl(p.name_ar)} alt="" />
                        </span>
                        <span>
                          <Link to={`/products/${p.id}`} className="strong" onClick={(e) => e.stopPropagation()}>
                            {p.name_ar}
                          </Link>
                          {p.sku && <small className="muted num block">{p.sku}</small>}
                        </span>
                      </span>
                    </td>
                    <td data-label="الفئة" className="muted">
                      {p.category?.name_ar ?? '—'}
                    </td>
                    <td data-label="الأسعار">
                      <span className="unit-prices">
                        {(p.units ?? [])
                          .filter((u) => u.is_active)
                          .map((u) => (
                            <span key={u.id} className={`unit-price${u.is_default_sale ? ' main' : ''}`}>
                              <span className="num">{u.sale_price ? formatMoney(u.sale_price) : '—'}</span>
                              <small>/ {UNIT_SHORT[u.unit_code ?? ''] ?? u.unit_name_ar}</small>
                            </span>
                          ))}
                      </span>
                    </td>
                    <td data-label="حد التنبيه" className="end num muted">
                      {formatQty(p.min_stock_qty)} {UNIT_SHORT[p.base_unit_code ?? ''] ?? ''}
                    </td>
                    <td data-label="الحالة">
                      <span className={`tag ${p.is_active ? 'ok' : 'muted'}`}>{p.is_active ? 'نشط' : 'موقوف'}</span>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )
      )}
    </>
  );
}
