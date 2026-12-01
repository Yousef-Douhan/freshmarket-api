import { useState } from 'react';
import { Icon } from '../components/Icon';
import { illustrationUrl, tintFor } from '../lib/illustrations';
import { formatMoney, formatQty, parse } from '../lib/money';
import { CartPanel } from '../pos/CartPanel';
import { useCart } from '../pos/cart';
import { stockStateOf, unitShort, useCatalog, useCategories, type CatalogItem } from '../pos/catalog';
import { QuantityDialog } from '../pos/QuantityDialog';
import { SyncPill } from '../sync/SyncPill';
import { useSync } from '../sync/SyncContext';

/**
 * نقطة البيع (القسم 11.2): تقرأ من قاعدة المتصفح فقط، فتعمل دون إنترنت بعد أول مزامنة.
 * الكمبيوتر: المنتجات وبجانبها الفاتورة. الجوال: المنتجات وشريط السلة في الأسفل، والفاتورة شاشة كاملة.
 */
export function PosPage() {
  const catalog = useCatalog();
  const categories = useCategories();
  const cart = useCart();
  const sync = useSync();
  const [query, setQuery] = useState('');
  const [categoryId, setCategoryId] = useState<number | null>(null);
  const [picked, setPicked] = useState<CatalogItem | null>(null);
  const [cartOpen, setCartOpen] = useState(false);

  const q = query.trim().toLowerCase();
  const searching = q !== '';
  const shown = (catalog ?? []).filter(
    (item) =>
      // البحث يشمل كل الفئات، حتى لا يضيع منتج لأن فئة أخرى مختارة
      (searching || categoryId === null || item.product.category_id === categoryId) &&
      (!searching ||
        item.product.name_ar.toLowerCase().includes(q) ||
        (item.product.name_en ?? '').toLowerCase().includes(q) ||
        (item.product.sku ?? '').toLowerCase().includes(q) ||
        item.saleUnit.barcode === q),
  );

  return (
    <div className="pos">
      <div className="pos-main">
        <div className="pos-head">
          <div>
            <h1>نقطة البيع</h1>
            <p className="muted">{catalog ? `${catalog.length} منتج` : 'جارٍ التحميل…'}</p>
          </div>
          <SyncPill />
        </div>

        <div className="pos-search">
          <div className="input-wrap">
            <span className="input-icon">
              <Icon name="search" size={20} />
            </span>
            <input
              className="input has-action"
              placeholder="ابحث باسم المنتج أو الباركود"
              value={query}
              onChange={(e) => setQuery(e.target.value)}
              onKeyDown={(e) => {
                // ماسح الباركود يكتب الرقم ثم Enter: نتيجة واحدة تُفتح مباشرة
                if (e.key === 'Enter' && shown.length === 1) setPicked(shown[0]);
              }}
              aria-label="بحث عن منتج"
            />
            {query && (
              <button type="button" className="input-action" onClick={() => setQuery('')} aria-label="مسح البحث">
                <Icon name="close" size={18} />
              </button>
            )}
          </div>
        </div>

        <div className="chips-row" role="tablist" aria-label="الفئات">
          <button type="button" role="tab" aria-selected={searching || categoryId === null} className={searching || categoryId === null ? 'on' : ''} onClick={() => setCategoryId(null)}>
            الكل
          </button>
          {categories.map((c) => (
            <button
              key={c.id}
              type="button"
              role="tab"
              aria-selected={!searching && categoryId === c.id}
              className={!searching && categoryId === c.id ? 'on' : ''}
              onClick={() => {
                setCategoryId(c.id);
                setQuery('');
              }}
            >
              {c.name_ar}
            </button>
          ))}
        </div>

        {catalog === undefined ? (
          <div className="grid">
            {Array.from({ length: 8 }, (_, i) => (
              <div key={i} className="skeleton" style={{ height: 196 }} />
            ))}
          </div>
        ) : catalog.length === 0 ? (
          <div className="card empty">
            <div className="art">
              <Icon name={sync.running ? 'cloud' : 'box'} size={30} />
            </div>
            <h2>{sync.running ? 'جارٍ تحميل المنتجات…' : 'لا توجد منتجات بعد'}</h2>
            <p style={{ margin: '0 0 14px' }}>{sync.error ?? 'التحميل الأول يحتاج اتصالاً بالخادم مرة واحدة.'}</p>
            {!sync.running && (
              <button type="button" className="btn btn-primary" onClick={() => void sync.syncNow()}>
                <Icon name="refresh" size={18} />
                مزامنة الآن
              </button>
            )}
          </div>
        ) : shown.length === 0 ? (
          <div className="card empty">
            <div className="art">
              <Icon name="search" size={30} />
            </div>
            <h2>لا نتائج</h2>
            <p style={{ margin: 0 }}>جرّب اسماً آخر أو فئة أخرى.</p>
          </div>
        ) : (
          <div className="grid">
            {shown.map((item) => (
              <ProductCard key={item.product.id} item={item} inCart={cart.quantityOf(item.product.id)} onPick={() => setPicked(item)} />
            ))}
          </div>
        )}
      </div>

      <aside className={`pos-cart${cartOpen ? ' open' : ''}`}>
        <CartPanel onClose={cartOpen ? () => setCartOpen(false) : undefined} />
      </aside>

      {cart.lines.length > 0 && !cartOpen && (
        <button type="button" className="cart-bar" onClick={() => setCartOpen(true)}>
          <span className="count">{cart.lines.length} صنف</span>
          عرض الفاتورة
          <span className="num total">{formatMoney(cart.total)}</span>
        </button>
      )}

      {picked && <QuantityDialog productId={picked.product.id} productName={picked.product.name_ar} onClose={() => setPicked(null)} />}
    </div>
  );
}

function ProductCard({ item, inCart, onPick }: { item: CatalogItem; inCart: ReturnType<typeof parse> | null; onPick: () => void }) {
  const state = stockStateOf(item);
  const qty = item.stock ? formatQty(item.stock.quantity) : '';
  const stockLabel = { available: `متوفر ${qty}`, low: `منخفض ${qty}`, out: 'نفد', unknown: '—' }[state];
  const name = item.product.name_ar;

  return (
    <button type="button" className={`product${inCart ? ' in-cart' : ''}${state === 'out' ? ' out' : ''}`} onClick={onPick}>
      <span className="art" style={{ background: tintFor(name) }}>
        <img src={item.product.image_url ?? illustrationUrl(name)} alt="" loading="lazy" />
      </span>
      {inCart && <span className="badge num">{formatQty(inCart)}</span>}
      <span className="name-row">
        <strong>{name}</strong>
        <small className={`stock ${state}`}>{stockLabel}</small>
      </span>
      <span className="price-row">
        <span className="price num">
          {formatMoney(item.saleUnit.sale_price, { currency: null })}
          <small> ₪/{unitShort(item.unit)}</small>
        </span>
        <span className="plus" aria-hidden="true">
          <Icon name="plus" size={16} strokeWidth={2.4} />
        </span>
      </span>
    </button>
  );
}
