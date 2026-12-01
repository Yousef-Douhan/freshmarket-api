import { useLocation } from 'react-router';
import { Icon } from '../components/Icon';
import { PAGES } from '../layout/nav';

/** صفحة لم تُبنَ بعد. */
export function SoonPage() {
  const { pathname } = useLocation();
  const page = Object.values(PAGES).find((p) => p.to === pathname);

  return (
    <>
      <div className="page-head">
        <h1>{page?.label ?? 'الصفحة'}</h1>
      </div>
      <div className="card empty">
        <div className="art">
          <Icon name={page?.icon ?? 'construction'} size={32} />
        </div>
        <h2>قيد البناء</h2>
        <p style={{ margin: 0 }}>هذه الصفحة في المراحل القادمة.</p>
      </div>
    </>
  );
}
