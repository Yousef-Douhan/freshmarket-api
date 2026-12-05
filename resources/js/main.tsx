import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import { BrowserRouter } from 'react-router';
import { App } from './Root';
import { AuthProvider } from './auth/AuthContext';
import { registerPwa } from './pwa/pwa';
import '../css/app.css';
import '../css/pos.css';
import '../css/invoices.css';
import '../css/customers.css';
import '../css/cash.css';
import '../css/products.css';
import '../css/stock.css';
import '../css/purchases.css';
import '../css/reports.css';
import '../css/users.css';

registerPwa();

createRoot(document.getElementById('root')!).render(
  <StrictMode>
    <BrowserRouter>
      <AuthProvider>
        <App />
      </AuthProvider>
    </BrowserRouter>
  </StrictMode>,
);
