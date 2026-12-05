import { useEffect, useRef, useState } from 'react';
import { Link, useNavigate, useParams } from 'react-router';
import { useSession } from '../auth/AuthContext';
import { Icon } from '../components/Icon';
import { ApiError } from '../lib/api';
import { shrinkImage } from '../lib/image';
import { illustrationUrl, tintFor } from '../lib/illustrations';
import { formatMoney, tryParse, westernDigits } from '../lib/money';
import type { CategoryDef, ProductRow, UnitDef } from '../products/types';
import { useSync } from '../sync/SyncContext';

interface UnitForm {
  key: string;
  existing: boolean;
  unit_id: number | '';
  conversion_factor: string;
  barcode: string;
  sale_price: string;
  purchase_price: string;
  is_default_sale: boolean;
  is_default_purchase: boolean;
  is_active: boolean;
}

let keySeq = 0;
const newUnit = (patch: Partial<UnitForm> = {}): UnitForm => ({
  key: `u${++keySeq}`,
  existing: false,
  unit_id: '',
  conversion_factor: '1',
  barcode: '',
  sale_price: '',
  purchase_price: '',
  is_default_sale: false,
  is_default_purchase: false,
  is_active: true,
  ...patch,
});

/**
 * إضافة منتج أو تعديله مع وحداته (القسم 6.2): الوحدة الأساسية بمعامل 1، ووحدات أخرى (صندوق = 10 كغم).
 * الأسعار هنا للوحدات الجديدة فقط؛ تغيير سعر وحدة قائمة يتم من "أسعار اليوم" حتى يُسجَّل في سجل الأسعار.
 */
export function ProductFormPage() {
  const { id } = useParams();
  const editing = id !== undefined && id !== 'new';
  const { api } = useSession();
  const sync = useSync();
  const navigate = useNavigate();

  const [categories, setCategories] = useState<CategoryDef[]>([]);
  const [units, setUnits] = useState<UnitDef[]>([]);
  const [loaded, setLoaded] = useState(!editing);
  const [nameAr, setNameAr] = useState('');
  const [nameEn, setNameEn] = useState('');
  const [sku, setSku] = useState('');
  const [categoryId, setCategoryId] = useState<number | ''>('');
  const [baseUnitId, setBaseUnitId] = useState<number | ''>('');
  const [minStock, setMinStock] = useState('0');
  const [isActive, setIsActive] = useState(true);
  const [rows, setRows] = useState<UnitForm[]>([newUnit({ is_default_sale: true, is_default_purchase: true })]);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<ApiError | null>(null);
  const [imageUrl, setImageUrl] = useState<string | null>(null);
  const [photoBusy, setPhotoBusy] = useState(false);
  const [photoError, setPhotoError] = useState<string | null>(null);
  const fileInput = useRef<HTMLInputElement>(null);

  useEffect(() => {
    void (async () => {
      try {
        const [c, u, p] = await Promise.all([
          api.get<{ data: CategoryDef[] }>('/categories'),
          api.get<{ data: UnitDef[] }>('/units'),
          editing ? api.get<{ data: ProductRow }>(`/products/${id}`) : Promise.resolve(null),
        ]);
        setCategories(c.data.filter((x) => x.is_active));
        setUnits(u.data);
        if (p) {
          const prod = p.data;
          setNameAr(prod.name_ar);
          setNameEn(prod.name_en ?? '');
          setSku(prod.sku ?? '');
          setCategoryId(prod.category_id);
          setBaseUnitId(prod.base_unit_id);
          setMinStock(prod.min_stock_qty);
          setIsActive(prod.is_active);
          setImageUrl(prod.image_url);
          setRows(
            (prod.units ?? []).map((pu) =>
              newUnit({
                existing: true,
                unit_id: pu.unit_id,
                conversion_factor: pu.conversion_factor.replace(/\.?0+$/, ''),
                barcode: pu.barcode ?? '',
                sale_price: pu.sale_price ?? '',
                purchase_price: pu.purchase_price ?? '',
                is_default_sale: pu.is_default_sale,
                is_default_purchase: pu.is_default_purchase,
                is_active: pu.is_active,
              }),
            ),
          );
        }
        setLoaded(true);
      } catch (e) {
        setError(e instanceof ApiError ? e : new ApiError('تعذر التحميل.'));
      }
    })();
  }, [api, editing, id]);

  // الوحدة الأساسية دائماً أول صف وبمعامل 1
  function setBase(unitId: number | '') {
    setBaseUnitId(unitId);
    setRows((r) => {
      const [first, ...rest] = r;
      return [{ ...first, unit_id: unitId, conversion_factor: '1' }, ...rest.filter((x) => x.unit_id !== unitId)];
    });
  }

  function update(key: string, patch: Partial<UnitForm>) {
    setRows((r) =>
      r.map((x) => {
        if (x.key === key) return { ...x, ...patch };
        // افتراضي واحد فقط للبيع وواحد للشراء
        return {
          ...x,
          ...(patch.is_default_sale ? { is_default_sale: false } : {}),
          ...(patch.is_default_purchase ? { is_default_purchase: false } : {}),
        };
      }),
    );
  }

  const unitName = (uid: number | '') => units.find((u) => u.id === uid)?.name_ar ?? '';
  const baseName = unitName(baseUnitId);

  async function save() {
    setBusy(true);
    setError(null);
    const num = (v: string) => westernDigits(v).trim();
    const body = {
      name_ar: nameAr.trim(),
      name_en: nameEn.trim() || null,
      sku: sku.trim() || (editing ? undefined : null),
      category_id: categoryId,
      ...(editing ? {} : { base_unit_id: baseUnitId }),
      min_stock_qty: num(minStock) || '0',
      is_active: isActive,
      units: rows
        .filter((r) => r.unit_id !== '')
        .map((r) => ({
          unit_id: r.unit_id,
          conversion_factor: num(r.conversion_factor),
          barcode: r.barcode.trim() || null,
          is_default_sale: r.is_default_sale,
          is_default_purchase: r.is_default_purchase,
          ...(editing ? { is_active: r.is_active } : {}),
          // السعر يُرسل للوحدات الجديدة فقط
          ...(!r.existing && num(r.sale_price) ? { sale_price: num(r.sale_price) } : {}),
          ...(!r.existing && num(r.purchase_price) ? { purchase_price: num(r.purchase_price) } : {}),
        })),
    };
    try {
      const res = editing
        ? await api.put<{ data: ProductRow }>(`/products/${id}`, body)
        : await api.post<{ data: ProductRow }>('/products', body);
      void sync.syncNow(); // يصل المنتج لنقطة البيع فوراً
      navigate(`/products/${res.data.id}`, { replace: true });
      if (editing) window.scrollTo({ top: 0 });
    } catch (e) {
      setError(e instanceof ApiError ? e : new ApiError('تعذر الحفظ.'));
    } finally {
      setBusy(false);
    }
  }

  async function uploadPhoto(file: File) {
    if (!editing) return;
    setPhotoBusy(true);
    setPhotoError(null);
    try {
      const form = new FormData();
      const blob = await shrinkImage(file);
      form.append('image', blob, blob === file ? file.name : 'photo.jpg');
      const res = await api.postForm<{ data: ProductRow }>(`/products/${id}/image`, form);
      setImageUrl(res.data.image_url);
      void sync.syncNow(); // تظهر الصورة في نقطة البيع
    } catch (e) {
      setPhotoError(e instanceof ApiError ? (e.field('image') ?? (e.isOffline ? 'رفع الصورة يحتاج اتصالاً بالخادم.' : e.message)) : 'تعذر رفع الصورة.');
    } finally {
      setPhotoBusy(false);
      if (fileInput.current) fileInput.current.value = '';
    }
  }

  async function removePhoto() {
    if (!editing || !window.confirm('حذف صورة المنتج والرجوع للرسمة؟')) return;
    setPhotoBusy(true);
    setPhotoError(null);
    try {
      await api.delete(`/products/${id}/image`);
      setImageUrl(null);
      void sync.syncNow();
    } catch (e) {
      setPhotoError(e instanceof ApiError ? e.message : 'تعذر حذف الصورة.');
    } finally {
      setPhotoBusy(false);
    }
  }

  const fieldErr = (k: string) => error?.field(k);
  const unitErr = (i: number, k: string) => error?.field(`units.${i}.${k}`);
  const valid = nameAr.trim() && categoryId !== '' && baseUnitId !== '' && rows.some((r) => r.is_default_sale) && rows.every((r) => r.unit_id !== '' && tryParse(r.conversion_factor)?.gt(0));

  return (
    <>
      <Link to="/products" className="back-link">
        <Icon name="arrowLeft" size={18} />
        كل المنتجات
      </Link>
      <div className="page-head">
        <span className="product-cell">
          <span className="thumb big" style={{ background: tintFor(nameAr || 'خس') }}>
            <img src={imageUrl ?? illustrationUrl(nameAr || 'خس')} alt="" className={imageUrl ? 'photo' : undefined} />
          </span>
          <h1>{editing ? nameAr || 'تعديل المنتج' : 'منتج جديد'}</h1>
        </span>
        <div className="actions">
          {editing && (
            <Link to="/prices" className="btn btn-ghost">
              <Icon name="tag" size={18} />
              تغيير الأسعار
            </Link>
          )}
          <button type="button" className="btn btn-accent" disabled={busy || !valid || !loaded} onClick={() => void save()}>
            {busy ? <span className="spinner" /> : 'حفظ'}
          </button>
        </div>
      </div>

      {error && (
        <div className="alert alert-danger" role="alert" style={{ marginBottom: 14 }}>
          <Icon name="alert" size={20} />
          {error.isOffline ? 'حفظ المنتجات يحتاج اتصالاً بالخادم.' : Object.keys(error.fieldErrors).length ? 'راجع الحقول المعلّمة بالأحمر.' : error.message}
        </div>
      )}

      {!loaded ? (
        <div className="skeleton" style={{ height: 400 }} />
      ) : (
        <div className="form-grid">
          {editing && (
            <section className="card panel photo-panel">
              <span className="photo-preview" style={{ background: tintFor(nameAr || 'خس') }}>
                <img src={imageUrl ?? illustrationUrl(nameAr || 'خس')} alt={nameAr} className={imageUrl ? 'photo' : undefined} />
              </span>
              <div className="grow">
                <h2 className="section-title">صورة المنتج</h2>
                <p className="muted" style={{ margin: '0 0 10px' }}>
                  {imageUrl ? 'تظهر هذه الصورة في نقطة البيع بدل الرسمة.' : 'المنتج يظهر برسمة جاهزة. صوّره ليعرفه الكاشير أسرع.'}
                </p>
                <div className="actions">
                  <input
                    ref={fileInput}
                    type="file"
                    accept="image/jpeg,image/png,image/webp"
                    hidden
                    onChange={(e) => {
                      const f = e.target.files?.[0];
                      if (f) void uploadPhoto(f);
                    }}
                  />
                  <button type="button" className="btn btn-ghost" disabled={photoBusy} onClick={() => fileInput.current?.click()}>
                    {photoBusy ? <span className="spinner" /> : <Icon name="plus" size={18} />}
                    {imageUrl ? 'تغيير الصورة' : 'رفع صورة'}
                  </button>
                  {imageUrl && (
                    <button type="button" className="btn btn-ghost danger" disabled={photoBusy} onClick={() => void removePhoto()}>
                      حذف الصورة
                    </button>
                  )}
                </div>
                {photoError && <span className="field-error">{photoError}</span>}
              </div>
            </section>
          )}
          <section className="card panel form-stack">
            <h2 className="section-title">البيانات الأساسية</h2>
            <div className="two-cols">
              <div className="field">
                <label htmlFor="p-name">الاسم بالعربي</label>
                <input id="p-name" className="input plain" value={nameAr} onChange={(e) => setNameAr(e.target.value)} aria-invalid={!!fieldErr('name_ar')} />
                {fieldErr('name_ar') && <span className="field-error">{fieldErr('name_ar')}</span>}
              </div>
              <div className="field">
                <label htmlFor="p-name-en">الاسم بالإنجليزي (اختياري)</label>
                <input id="p-name-en" className="input plain" dir="ltr" value={nameEn} onChange={(e) => setNameEn(e.target.value)} />
              </div>
              <div className="field">
                <label htmlFor="p-cat">الفئة</label>
                <select id="p-cat" className="input select" value={categoryId} onChange={(e) => setCategoryId(e.target.value ? Number(e.target.value) : '')} aria-invalid={!!fieldErr('category_id')}>
                  <option value="">اختر…</option>
                  {categories.map((c) => (
                    <option key={c.id} value={c.id}>
                      {c.name_ar}
                    </option>
                  ))}
                </select>
                {fieldErr('category_id') && <span className="field-error">{fieldErr('category_id')}</span>}
              </div>
              <div className="field">
                <label htmlFor="p-sku">الرمز (SKU)</label>
                <input id="p-sku" className="input plain num" dir="ltr" value={sku} onChange={(e) => setSku(e.target.value)} placeholder="اختياري" />
                {fieldErr('sku') && <span className="field-error">{fieldErr('sku')}</span>}
              </div>
              <div className="field">
                <label htmlFor="p-base">الوحدة الأساسية للمخزون</label>
                <select id="p-base" className="input select" value={baseUnitId} disabled={editing} onChange={(e) => setBase(e.target.value ? Number(e.target.value) : '')}>
                  <option value="">اختر…</option>
                  {units.map((u) => (
                    <option key={u.id} value={u.id}>
                      {u.name_ar}
                    </option>
                  ))}
                </select>
                {editing && <small className="muted">لا تتغير بعد إنشاء المنتج، لأن المخزون محسوب بها.</small>}
              </div>
              <div className="field">
                <label htmlFor="p-min">حد تنبيه نقص المخزون {baseName && `(${baseName})`}</label>
                <input id="p-min" className="input plain num" dir="ltr" inputMode="decimal" value={minStock} onChange={(e) => setMinStock(e.target.value)} />
                {fieldErr('min_stock_qty') && <span className="field-error">{fieldErr('min_stock_qty')}</span>}
              </div>
            </div>
            <label className="switch">
              <input type="checkbox" checked={isActive} onChange={(e) => setIsActive(e.target.checked)} />
              <span>نشط ويظهر في نقطة البيع</span>
            </label>
          </section>

          <section className="card panel form-stack">
            <div className="panel-head" style={{ margin: 0 }}>
              <h2 className="section-title">الوحدات والأسعار</h2>
              <button type="button" className="btn btn-ghost" disabled={rows.length >= 5 || baseUnitId === ''} onClick={() => setRows((r) => [...r, newUnit()])}>
                <Icon name="plus" size={18} />
                وحدة
              </button>
            </div>
            {fieldErr('units') && <span className="field-error">{fieldErr('units')}</span>}

            {rows.map((r, i) => {
              const isBase = i === 0;
              const usedIds = rows.filter((x) => x.key !== r.key).map((x) => x.unit_id);
              return (
                <div className={`unit-row${r.is_active ? '' : ' off'}`} key={r.key}>
                  <div className="unit-row-head">
                    <strong>{isBase ? 'الوحدة الأساسية' : `وحدة ${i + 1}`}</strong>
                    {!isBase && !r.existing && (
                      <button type="button" className="line-remove" onClick={() => setRows((x) => x.filter((y) => y.key !== r.key))} aria-label="حذف الوحدة">
                        <Icon name="close" size={18} />
                      </button>
                    )}
                    {!isBase && r.existing && (
                      <label className="mini-switch">
                        <input type="checkbox" checked={r.is_active} onChange={(e) => update(r.key, { is_active: e.target.checked })} />
                        نشطة
                      </label>
                    )}
                  </div>
                  <div className="unit-grid">
                    <div className="field">
                      <label>الوحدة</label>
                      <select
                        className="input select"
                        value={r.unit_id}
                        disabled={isBase || r.existing}
                        onChange={(e) => update(r.key, { unit_id: e.target.value ? Number(e.target.value) : '' })}
                      >
                        <option value="">اختر…</option>
                        {units
                          .filter((u) => !usedIds.includes(u.id))
                          .map((u) => (
                            <option key={u.id} value={u.id}>
                              {u.name_ar}
                            </option>
                          ))}
                      </select>
                    </div>
                    <div className="field">
                      <label>تساوي كم {baseName || 'من الأساسية'}</label>
                      <input
                        className="input plain num"
                        dir="ltr"
                        inputMode="decimal"
                        value={r.conversion_factor}
                        disabled={isBase}
                        onChange={(e) => update(r.key, { conversion_factor: e.target.value })}
                        aria-invalid={!!unitErr(i, 'conversion_factor')}
                      />
                      {unitErr(i, 'conversion_factor') && <span className="field-error">{unitErr(i, 'conversion_factor')}</span>}
                    </div>
                    <div className="field">
                      <label>سعر البيع (₪)</label>
                      {r.existing ? (
                        <div className="readonly-price num">{r.sale_price ? formatMoney(r.sale_price) : '—'}</div>
                      ) : (
                        <input className="input plain num" dir="ltr" inputMode="decimal" value={r.sale_price} onChange={(e) => update(r.key, { sale_price: e.target.value })} aria-invalid={!!unitErr(i, 'sale_price')} />
                      )}
                      {unitErr(i, 'sale_price') && <span className="field-error">{unitErr(i, 'sale_price')}</span>}
                    </div>
                    <div className="field">
                      <label>سعر الشراء (₪)</label>
                      {r.existing ? (
                        <div className="readonly-price num">{r.purchase_price ? formatMoney(r.purchase_price) : '—'}</div>
                      ) : (
                        <input className="input plain num" dir="ltr" inputMode="decimal" value={r.purchase_price} onChange={(e) => update(r.key, { purchase_price: e.target.value })} />
                      )}
                    </div>
                    <div className="field">
                      <label>الباركود</label>
                      <input className="input plain num" dir="ltr" value={r.barcode} onChange={(e) => update(r.key, { barcode: e.target.value })} aria-invalid={!!unitErr(i, 'barcode')} />
                      {unitErr(i, 'barcode') && <span className="field-error">{unitErr(i, 'barcode')}</span>}
                    </div>
                    <div className="defaults">
                      <label className="mini-switch">
                        <input type="radio" name="default-sale" checked={r.is_default_sale} onChange={() => update(r.key, { is_default_sale: true })} />
                        وحدة البيع الافتراضية
                      </label>
                      <label className="mini-switch">
                        <input type="radio" name="default-purchase" checked={r.is_default_purchase} onChange={() => update(r.key, { is_default_purchase: true })} />
                        وحدة الشراء الافتراضية
                      </label>
                    </div>
                  </div>
                </div>
              );
            })}
            {editing && <p className="muted small" style={{ margin: 0 }}>أسعار الوحدات القائمة تتغير من صفحة «أسعار اليوم»، حتى تُحفظ في سجل الأسعار.</p>}
          </section>
        </div>
      )}
    </>
  );
}
