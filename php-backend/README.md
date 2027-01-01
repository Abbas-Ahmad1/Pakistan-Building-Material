# Hardware Store POS & ERP - PHP 8.2+ REST API Backend

PHP backend for the Pakistan Building Materials POS & ERP system,
designed for standard shared hosting / cPanel environments
(Hostinger, GoDaddy, Namecheap, Bluehost, etc.).

Status (honest, per the 2027-01-01 grand audit): controlled testing
on the demo is done and audit fix batches are applied there; the
system is **not live in production yet**. Before a client pilot:
real-host checks (HTTPS, MariaDB vs MySQL behaviour, printer
output), opening register data entry, and the deployment steps in
`DEPLOYMENT_CPANEL.md` still remain. Do not describe this backend
as "production-ready" until those checks pass on the real host.

## Directory Layout
```
php-backend/
├── config/
│   ├── config.php          # Application settings & session lifetime
│   └── database.php        # MySQL PDO connection credentials
├── controllers/
│   ├── AuthController.php          # Session tokens, login, role RBAC
│   ├── ProductsController.php      # Products catalog & branch stock
│   ├── SalesController.php         # Atomic sales, returns, payments & delivery
│   ├── CustomersController.php      # Khata ledger, receivables & payments
│   ├── SuppliersController.php      # Supplier ledger, payables & payments
│   ├── PurchasesController.php      # Atomic purchase orders & stock inward
│   ├── CashDrawerController.php     # Shifts, petty cash expenses & Z-Report
│   ├── BranchesController.php       # Multi-branch stock matrix & transfers
│   ├── CategoriesController.php     # Categories & subcategories
│   ├── QuotationsController.php     # Quotations & auto-conversion to sales
│   ├── InventoryController.php      # Stock valuation, adjustments & audit trail
│   ├── ExpensesController.php       # Operating expenses & categories
│   ├── ReportsController.php        # P&L financial analysis, bestsellers, dead-stock
│   ├── ZakatController.php          # Shariah wealth & nisab calculation
│   ├── AuditLogsController.php      # System activity audit logs
│   ├── DashboardController.php      # Dashboard summary figures
│   ├── OpeningBalancesController.php    # Opening cash/bank balances
│   ├── OpeningPayablesController.php    # Supplier opening payables
│   ├── OpeningReceivablesController.php # Customer opening udhaar
│   ├── SettingsController.php       # Store settings & receipt preferences
│   ├── UploadController.php         # Product image upload handler
│   ├── PaintCardsController.php     # Paint card claims (migration 025)
│   ├── HawalaController.php         # Hawala hundi + orders + CNIC (027-030)
│   ├── HawalaFormController.php     # Saudi assistant form link/PIN + pending requests (037+)
│   ├── RiyalController.php          # Riyal received/sold + profit (043+)
│   ├── LoadingFeesController.php    # Loading/unloading mazdoor amanat (036)
│   ├── GeneralUdhaarController.php  # General cash udhaar loans/repayments (038, ADMIN-only)
│   ├── PasskeyController.php        # ADMIN fingerprint/passkey login (048+)
│   └── UsersController.php          # User accounts management
├── core/
│   ├── Policy.php          # Cashier caps (5% discount, wholesale/custom ADMIN-only, Rs. 5,000 cash expense)
│   ├── Idempotency.php     # Idempotency-Key parsing + request-hash replay rules
│   ├── Database.php        # Singleton PDO wrapper with transaction methods
│   ├── Request.php         # Input parsing, headers & token extractor
│   ├── Response.php        # Standard JSON API responses
│   ├── Router.php          # URL routing & dynamic parameters
│   ├── Auth.php            # Security & session authentication
│   ├── Migrator.php        # Schema migration runner (CLI / ADMIN API)
│   ├── PhoneNumber.php     # Mobile normalisation (03/+92 = one customer)
│   ├── InvoiceHelper.php   # Invoice numbering helpers
│   ├── RateLimiter.php     # Login/general throttling
│   ├── SearchHelper.php    # LIKE escaping for search
│   ├── ImageUrl.php        # Product image URL validation
│   ├── InventoryBatchHelper.php     # Batch allocation helpers
│   ├── CustomerPaymentService.php   # Khata payment allocation/reversal
│   ├── CustomerPaymentException.php
│   ├── SupplierPaymentService.php   # Supplier payment allocation/reversal
│   ├── SupplierPaymentException.php
│   ├── CnicCrypto.php               # CNIC encryption at rest (key backed up separately)
│   ├── DrawerCashHelper.php         # Drawer cash in/out posting shared by money flows
│   ├── InputValidation.php          # Shared request field validation
│   ├── Quantity.php                 # Quantity parsing/rounding rules
│   └── WebAuthn.php                 # Passkey (WebAuthn) verification helpers
├── migrations/             # Numbered schema migrations (001-052 pre-applied on fresh install)
├── uploads/                # Product images; .htaccess serves jpg/png/webp/gif only, scripts denied
├── .htaccess               # Apache 2.4/LiteSpeed rewrite rules & security headers
├── .env.example            # Copy to .env (never commit .env); CORS_ORIGINS stays commented for single-domain
├── database.sql            # MySQL 8+ table definitions & foreign keys (FRESH INSTALL ONLY: drops all tables)
├── seed.sql                # CLEAN fresh-start seed (roles, 1 branch, categories, walk-in, neutral settings; NO users/demo data)
├── seed-demo.sql           # DEMO/TEST data only - never import into a client database
├── scripts/backup.php      # CLI-only mysqldump backup + SHA-256 sidecar; --verify checks a dump
├── migrate_schema.php      # CLI migration runner/status (web access blocked; ADMIN API fallback exists)
├── migrate.php             # One-time SQLite to MySQL script (CLI only, never deploy web-accessible)
└── index.php               # Single entry point for all API requests
```

## Setup Instructions
1. Back up first if there is any doubt, confirm the target database is
   brand-new and empty (`SHOW TABLES;` returns nothing), then import
   `database.sql` into it. Its fresh-install guard (DB-01) aborts the
   import before any `DROP` if a table it would drop already contains
   rows — if it aborts, stop: use migrations for updates and backups
   for restores, never edit out the guard or import with `--force`.
2. Import `seed.sql` (clean fresh-start seed). For disposable test databases only, additionally import `seed-demo.sql` for demo products/customers.
3. Verify the fresh install: `cd php-backend && php migrate_schema.php --status` — migrations 001–052 are pre-applied by `database.sql` and should show as applied with 0 pending.
4. Configure database credentials in `.env` (see `.env.example`); with
   `APP_ENV=production`, `DB_NAME`, `DB_USER` and `DB_PASS` are required.
5. Set a random `SETUP_TOKEN` of at least 32 characters in `.env` first
   (SEC-01 fail closed: outside `APP_ENV=local`, setup is disabled with
   a clear error while the token is unset or too short). Then open the
   app and create the first administrator via the one-time setup form
   (password: at least 10 characters), entering the token. There are no default credentials; setup disables
   itself once any user exists — remove/rotate `SETUP_TOKEN` afterwards.
   Create cashier accounts from Users Management.
6. If migrating from SQLite (CLI only; never expose migrate.php on the web), run `php migrate.php` via command line.
7. Backups: `php scripts/backup.php` writes a timestamped dump plus a
   `.sql.sha256` checksum sidecar outside the web root (default
   `~/backups`, 14-day prune). Check a dump before restoring with
   `php scripts/backup.php --verify <dump>.sql.enc` (passphrase in the
   environment; checks checksum + HMAC). In production a backup
   passphrase (BACKUP_ENCRYPTION_PASSPHRASE, 16+ chars, copy kept in
   a password manager separately from the backups/server) is
   REQUIRED and dumps are AES-256 encrypted + HMAC-authenticated;
   BACKUP_ALLOW_PLAINTEXT=1 is the explicit plain-SQL opt-out.
8. See `DEPLOYMENT_CPANEL.md` in the project root for full deployment
   details (frontend build there is Bun: `bun install
   --frozen-lockfile && bun run build`, which type-checks first).
9. Runtime requirements beyond PHP 8.2+/MySQL: extensions
   `pdo_mysql`, `mbstring`, `json`, `openssl`, `fileinfo`, `gd`
   (image re-encode / EXIF stripping on upload) and `exif` (photo
   orientation); PHP `exec()` not disabled plus the `mysqldump` CLI
   for `scripts/backup.php`, and the `openssl` CLI if backup
   encryption is enabled. Pre-flight commands are in
   `DEPLOYMENT_CPANEL.md` step 1 — check them before deploying, since
   missing pieces fail silently (uploads without EXIF stripping,
   backups that never run).
10. Schema leftovers (D-19, documented — nothing dropped): every table
    in `database.sql` is still referenced by the PHP code, so there is
    no dead table safe to drop by hand. Known legacy-shaped data that
    must stay until a migration removes it deliberately: nullable
    branch/shift columns on pre-branch and pre-reversal rows (NULL =
    legacy, code handles it), `sale_loading_fee_adjustments` (written
    for audit; reporting reads the fee columns, so do not treat the
    table as the source of truth), and old settings keys that newer
    screens no longer edit. Removing any of these is a migration +
    data-check task, never a manual `DROP`/`DELETE` on a live database.
