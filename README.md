# Pakistan Building Materials POS — Frontend

React 19 + TypeScript + Vite + Tailwind CSS 4 single-page app: public
storefront/catalog for customers, plus the staff POS and management
screens (sales, khata/customers, purchases, inventory, branches,
paint card claims, hawala hundi, reports, profit & loss, zakat,
settings). It talks to the PHP/MySQL
backend in `php-backend/` over `/api/...` JSON endpoints.

## Run locally

```bash
bun install
bun run dev        # Vite dev server
bun run build      # tsc --noEmit + production build into dist/
bun run lint       # type-check only (tsc --noEmit)
```

By default API calls are same-origin (`/api/...`), which is how the
production cPanel deployment works. For local development against a
backend running elsewhere, set the API base URL:

```bash
VITE_API_BASE_URL=http://127.0.0.1:8080 bun run dev
```

## How it is organised

- `src/App.tsx` — shell, hash routing (`#/pos`, `#/sales`, `#/store`,
  `#/login`, ...; hash routing needs no server rewrite rules), lazy
  loading of admin screens, role gating (cashiers only see the counter
  screens).
- `src/pages/` — one component per screen; `PublicStorefront.tsx` is
  the customer website, `PosTerminal.tsx` the billing counter.
- `src/components/` — modals and shared pieces grouped by area
  (`pos/`, `products/`, `branches/`, `layout/`, `common/`).
- `src/context/` — `AuthContext` (session, idle timeout) and
  `SettingsContext` (store identity/currency from the settings table;
  the shop name, phones and WhatsApp number are never hard-coded in
  the UI — change them in Store Settings).
- `src/services/api.ts` — the single API helper (Bearer token,
  session-expiry handling, `skipAuth` for public endpoints).
- `src/utils/` — money/WhatsApp formatting, CSV export, idempotency
  keys for financial POSTs, QR/barcode generation.
- `src/hooks/` — shared hooks (e.g. Escape-to-close for modals).

## Deployment

Production deployment (building `dist/`, uploading with
`php-backend/`, database import/migrations, first-admin setup) is
documented step by step in `DEPLOYMENT_CPANEL.md`. The `dist/` folder
is gitignored and built at deploy time; there is no auto-deploy from
GitHub.

## Notes

- There is no frontend test suite yet; `bun run build` (type-check +
  bundle) is the automated gate. `test_e2e.py` at the repo root
  exercises the backend API against a disposable database and needs
  test credentials via environment variables — see its header.
- Store identity shown to customers comes from the backend settings
  (public subset when logged out). The only hard-coded identity left
  is the SEO title/meta in `index.html` and the developer credit.
