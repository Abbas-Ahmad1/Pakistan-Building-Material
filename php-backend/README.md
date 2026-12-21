# Hardware Store POS & ERP - PHP 8.2+ REST API Backend

Production-ready PHP backend for the Hardware Store POS & ERP system, designed for standard shared hosting / cPanel environments (Hostinger, GoDaddy, Namecheap, Bluehost, etc.).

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
│   ├── SettingsController.php       # Store settings & receipt preferences
│   ├── UploadController.php         # Product image upload handler
│   └── UsersController.php          # User accounts management
├── core/
│   ├── Policy.php          # Cashier caps (5% discount, wholesale/custom ADMIN-only, Rs. 5,000 cash expense)
│   ├── Idempotency.php     # Idempotency-Key parsing + request-hash replay rules
│   ├── Database.php        # Singleton PDO wrapper with transaction methods
│   ├── Request.php         # Input parsing, headers & token extractor
│   ├── Response.php        # Standard JSON API responses
│   ├── Router.php          # URL routing & dynamic parameters
│   └── Auth.php            # Security & session authentication
├── uploads/                # Permanent storage for uploaded product images
├── .htaccess               # Apache URL rewrite rules & security headers
├── database.sql            # MySQL 8+ table definitions & foreign keys
├── seed.sql                # CLEAN fresh-start seed (roles, 1 branch, categories, walk-in, neutral settings; NO users/demo data)
├── seed-demo.sql           # DEMO/TEST data only - never import into a client database
├── scripts/backup.php      # CLI-only timestamped mysqldump backup
├── migrate.php             # One-time SQLite to MySQL script (CLI only, never deploy web-accessible)
└── index.php               # Single entry point for all API requests
```

## Setup Instructions
1. Import `database.sql` into your MySQL 8+ database.
2. Import `seed.sql` (clean fresh-start seed). For disposable test databases only, additionally import `seed-demo.sql` for demo products/customers.
3. Verify the fresh install: `cd php-backend && php migrate_schema.php --status` — migrations 001–020 are pre-applied by `database.sql`/`seed.sql` and should show as applied with 0 pending.
4. Configure database credentials in `.env` (see `.env.example`); with
   `APP_ENV=production`, `DB_NAME`, `DB_USER` and `DB_PASS` are required.
5. Open the app and create the first administrator via the one-time setup
   form. There are no default credentials; setup disables itself once any
   user exists. Create cashier accounts afterwards from Users Management.
6. If migrating from SQLite (CLI only; never expose migrate.php on the web), run `php migrate.php` via command line.
7. See `DEPLOYMENT_CPANEL.md` in the project root for full deployment details.
