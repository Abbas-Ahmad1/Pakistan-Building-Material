# Complete Shared Hosting (cPanel) Deployment Guide
## Hardware Store POS & ERP (PHP 8.2+ & MySQL 8+)

This guide provides step-by-step instructions for deploying the Hardware Store POS & ERP system to standard shared hosting platforms like **Hostinger**, **GoDaddy**, **Namecheap**, **Bluehost**, **cPanel**, or any standard Linux Apache/Nginx + PHP + MySQL environment.

---

### Table of Contents
1. [Prerequisites & Server Requirements](#1-prerequisites--server-requirements)
2. [Database Setup (MySQL)](#2-database-setup-mysql)
3. [Migrating Existing Data from SQLite to MySQL](#3-migrating-existing-data-from-sqlite-to-mysql)
4. [Backend Deployment (`php-backend`)](#4-backend-deployment-php-backend)
5. [Frontend Build & Deployment (React / Vite)](#5-frontend-build--deployment-react--vite)
6. [Combined Single-Domain Setup (`public_html`)](#6-combined-single-domain-setup-public_html)
7. [Subdomain / Separate Domain Setup (Optional)](#7-subdomain--separate-domain-setup-optional)
8. [Apache `.htaccess` & Authorization Header Configuration](#8-apache-htaccess--authorization-header-configuration)
9. [First Administrator Setup & Verification](#9-first-administrator-setup--verification)
10. [Troubleshooting & FAQ](#10-troubleshooting--faq)

---

### 1. Prerequisites & Server Requirements

- **PHP Version:** PHP 8.2 or 8.3+ (available in cPanel under **Select PHP Version**).
- **PHP Extensions Required:**
  - `pdo_mysql` (PDO MySQL driver)
  - `openssl` (for secure token generation)
  - `mbstring` (for UTF-8 string handling)
  - `json` (for JSON API requests and responses)
  - `fileinfo` (for MIME-type image upload validation)
- **MySQL Version:** MySQL 8.0+ or MariaDB 10.5+.
- **Apache Modules:** `mod_rewrite`, `mod_headers`.

---

### 2. Database Setup (MySQL)

1. Log into your hosting **cPanel**.
2. Go to **MySQL Database Wizard** (or **Databases** > **MySQL Databases**).
3. **Step 1:** Create a new database name, e.g.: `u123456_hardware_store`.
4. **Step 2:** Create a new database user, e.g.: `u123456_dbuser`, with a strong password.
5. **Step 3:** Assign **ALL PRIVILEGES** to the user for this database.
6. Open **phpMyAdmin** from cPanel:
   - Select your new database.
   - Click the **Import** tab.
   - Choose `php-backend/database.sql` from your local machine and click **Go** (creates all 42 relational tables with indexes and foreign keys).
   - Next, import `php-backend/seed.sql` — the CLEAN fresh-start seed: roles, one main branch, building-material categories/subcategories, walk-in customer and neutral settings only. No demo products, customers, suppliers, stock or balances, and no users.
   - NEVER import `php-backend/seed-demo.sql` into a client database. It contains demo data for disposable test databases only.
   - Note: migrations 001–014 are pre-applied in a fresh install (`database.sql` records them in `schema_migrations`). Verify with `cd php-backend && php migrate_schema.php --status` — it should show 0 pending migrations.

---

### 3. Migrating Existing Data from SQLite to MySQL

If you want to migrate all live data directly from your existing `hardware_store.db` file to MySQL:

1. Update your MySQL connection details in `php-backend/config/database.php`:
   ```php
   'host'     => 'localhost',
   'database' => 'u123456_hardware_store',
   'username' => 'u123456_dbuser',
   'password' => 'YourStrongPasswordHere',
   ```
2. Run the migration script:
   - **Via SSH Terminal:**
     ```bash
     cd php-backend
     php migrate.php
     ```
   - **Or via Browser (temporary):**
     Upload `migrate.php` to your server and open `https://yourdomain.com/api/migrate.php` in your browser.
     *(Delete or protect `migrate.php` after migration completes).*

---

### 4. Backend Deployment (`php-backend`)

1. Open your cPanel **File Manager**.
2. Upload the contents of the `php-backend` folder to your target directory on the server:
   - **Option A (Inside an `/api` folder):** `public_html/api/`
   - **Option B (Root of a subdomain):** e.g., `api.yourdomain.com` (`public_html/api_subdomain/`)
3. Ensure the `uploads/` directory has write permissions (`chmod 755` or `chmod 775`).
4. In `php-backend/config/database.php`, ensure your MySQL credentials match your cPanel database.
5. Verify your backend health check by visiting:
   ```
   https://yourdomain.com/api/health
   ```
   You should receive:
   ```json
   {
     "success": true,
     "data": {
       "status": "healthy",
       "engine": "PHP 8.2.x",
       "database": "MySQL 8+"
     }
   }
   ```

---

### 5. Frontend Build & Deployment (React / Vite)

1. On your development machine, open the project directory in a terminal.
2. If your PHP backend is in `/api` on the same domain, no build configuration changes are needed.
3. If your PHP backend is hosted on a separate subdomain (e.g. `https://api.yourdomain.com`), set:
   ```env
   VITE_API_BASE_URL=https://api.yourdomain.com
   ```
4. Build the production React assets:
   ```bash
   npm run build
   ```
   This generates the static bundle in the `dist/` directory.

---

### 6. Combined Single-Domain Setup (`public_html`)

The most common cPanel setup is hosting both the React frontend and PHP API on the same domain:

```
public_html/
│
├── php-backend/                     <-- Upload the php-backend folder here
│   ├── config/
│   │   ├── config.php
│   │   └── database.php
│   ├── controllers/
│   │   ├── AuthController.php
│   │   ├── ProductsController.php
│   │   ├── SalesController.php
│   │   ├── CashDrawerController.php
│   │   ├── BranchesController.php
│   │   └── ... (all controllers)
│   ├── core/
│   │   ├── Database.php
│   │   ├── Request.php
│   │   ├── Response.php
│   │   ├── Router.php
│   │   └── Auth.php
│   ├── uploads/                     <-- Writeable folder (chmod 755)
│   ├── .htaccess                    <-- API route rewriting & authorization
│   └── index.php                    <-- API entry point
│
├── assets/                          <-- From frontend dist/assets/
│   ├── index-xxxx.js
│   └── index-xxxx.css
├── index.html                       <-- From frontend dist/index.html
├── favicon.ico
└── .htaccess                        <-- Frontend SPA route rewrite rules
```

#### Frontend Root `.htaccess` (`public_html/.htaccess`):
The repo ships `public/.htaccess`; Vite copies it into `dist/` automatically.
It routes `/api/*` to `php-backend/index.php` and falls back to `index.html`
for React client-side routing (so refreshing on `/sales` doesn't 404).
Single-domain setup needs no `VITE_API_BASE_URL` build variable.

---

### 7. Subdomain / Separate Domain Setup (Optional)

If you prefer hosting the backend on `api.yourhardwarestore.com` and the frontend on `yourhardwarestore.com`:
1. In cPanel, create a subdomain: `api.yourhardwarestore.com` pointing to `/public_html/api/`.
2. Upload `php-backend` contents directly into `/public_html/api/`.
3. In `php-backend/config/config.php`, add your frontend domain to `cors_origins`:
   ```php
   'cors_origins' => [
       'https://yourhardwarestore.com',
       'https://www.yourhardwarestore.com',
   ],
   ```
4. Build the frontend with `VITE_API_BASE_URL=https://api.yourhardwarestore.com`.

---

### 8. Apache `.htaccess` & Authorization Header Configuration

In shared hosting environments running PHP via FastCGI or CGI (Hostinger, GoDaddy, etc.), Apache strips the `Authorization: Bearer <token>` header by default.

The provided `php-backend/.htaccess` includes the fix:
```apache
<IfModule mod_rewrite.c>
    RewriteEngine On
    RewriteBase /

    # Pass Authorization header to PHP
    SetEnvIf Authorization "(.*)" HTTP_AUTHORIZATION=$1
    <IfModule mod_authz_core.c>
        CGIPassAuth On
    </IfModule>

    # Block direct access to configuration
    RewriteRule ^config/.*$ - [F,L]
    RewriteRule ^\.env.*$ - [F,L]
    RewriteRule ^database\.sql$ - [F,L]
    RewriteRule ^seed\.sql$ - [F,L]
    RewriteRule ^migrate\.php$ - [F,L]

    # Route API requests to index.php
    RewriteCond %{REQUEST_FILENAME} !-f
    RewriteCond %{REQUEST_FILENAME} !-d
    RewriteRule ^(.*)$ index.php [QSA,L]
</IfModule>
```

Additionally, `php-backend/core/Request.php` checks all fallback sources:
- `$_SERVER['HTTP_AUTHORIZATION']`
- `$_SERVER['REDIRECT_HTTP_AUTHORIZATION']`
- `apache_request_headers()`
- URL query parameter `?token=...`

---

### 9. First Administrator Setup & Verification

There are **no default credentials**. The seed creates roles, branches,
settings and catalog data, but no user accounts.

1. Open the application. While no user exists, the login screen shows the
   one-time **Create Administrator Account** setup form.
2. Enter the owner's name, a username, email and a strong password
   (minimum 8 characters). This creates the first ADMIN account.
3. The setup form then disables itself permanently (`POST /api/auth/setup`
   returns 409 once any user exists).
4. Sign in and create cashier accounts from **Users Management**, assigning
   each cashier to their branch. Cashiers cannot switch branches.
5. Set real shop name/address/phone in **Settings** (clean seed is neutral).

#### Opening data entry order (register se fresh start)
1. Branches: rename Main Branch, add other branches.
2. Users: cashiers with branch assignment.
3. Products with per-branch opening stock + cost (product form), or Stock
   Adjustment IN per branch afterwards.
4. Customers, then ADMIN **Opening Udhaar** per customer/branch (leave the
   original date blank if unknown — never invent a date).
5. Suppliers, then ADMIN **Opening Payable** per supplier/branch.
6. Opening cash/bank per branch: Business Reports > Daily Branch Report >
   Opening Cash/Bank Balance form (ADMIN). Shown as an opening figure in
   the daily report; it is not part of net cash movement.

#### Backup & restore
- Daily backup (server shell or cPanel cron, CLI only):
  `php php-backend/scripts/backup.php /home/USER/backups`
  It reads DB credentials from `php-backend/.env` and writes a timestamped
  SQL dump. Store backups OUTSIDE `public_html`, keep 14 days, copy one
  off-server weekly.
- Restore test (monthly): create a disposable database, import the dump
  (`mysql -u USER -p disposable_db < backup.sql`), compare table/row counts.
- There is deliberately no web-accessible backup endpoint.

#### Never upload to production
`seed-demo.sql`, legacy Node `server/`, `test_e2e.py`, `hardware_store.db`,
your local `.env` values in git, backup `.sql` files, `node_modules/`.

#### Post-deploy checks
Login/setup, create cashier, open shift, one cash sale with change, one
khata payment, daily branch report figures, product image upload, backup
script run + restore into a disposable database.

Security notes:
- Set `APP_ENV=production` and real `DB_NAME`/`DB_USER`/`DB_PASS` in
  `php-backend/.env`; production has no fallback database credentials.
- Single-domain deployment needs no `CORS_ORIGINS` entry. Never use `*`.
- Web access to `migrate_schema.php` is disabled unless `MIGRATION_KEY` is
  set in `.env` and sent via the `X-Migration-Key` header. Prefer the CLI
  or the ADMIN-only `/api/system/migrations/run` route.
- Do not deploy the legacy Node `server/` folder, `hardware_store.db`,
  `seed-demo.sql`, or `test_e2e.py` to production.

---

### 10. Troubleshooting & FAQ

#### Q: "Unauthorized: Invalid or expired authentication session" right after login
- **Cause:** Apache stripped the `Authorization` header.
- **Fix:** Ensure `php-backend/.htaccess` has `CGIPassAuth On` and `SetEnvIf Authorization "(.*)" HTTP_AUTHORIZATION=$1`.

#### Q: 404 Not Found on API endpoints like `/api/sales` or `/api/products`
- **Cause:** `mod_rewrite` is disabled or `.htaccess` is not being read.
- **Fix:** Verify `AllowOverride All` in Apache configuration, or ensure `.htaccess` is present in the API directory.

#### Q: Images fail to upload
- **Cause:** `uploads/` directory permissions.
- **Fix:** In cPanel File Manager, right click `php-backend/uploads/` > **Change Permissions** > Set to `755` (or `775`).

#### Q: Database connection error: "SQLSTATE[HY000] [2002] Connection refused"
- **Cause:** Wrong host or port.
- **Fix:** On shared hosting, MySQL host is almost always `localhost` or `127.0.0.1`. Verify database name and user prefix (cPanel usually prefixes usernames like `cpaneluser_dbname`).
