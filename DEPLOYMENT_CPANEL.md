# Deployment Guide — Hostinger (hPanel) & cPanel
## Pakistan Building Materials POS (PHP 8+ / MySQL + React frontend)

Production architecture:

- **Frontend:** React/Vite static build (`dist/` contents) in `public_html/`.
- **Backend:** PHP 8+ REST API in `public_html/php-backend/`, reached as
  `https://your-domain.example/api/...` (the root `.htaccess` rewrites
  `/api/*` to `php-backend/index.php`).
- **Database:** MySQL 8+ (or MariaDB 10.5+) on the same hosting account.
- Production is PHP/MySQL + the React frontend only. (The old legacy
  Node/SQLite `server/` code was removed from the repo on 2026-12-22
  with the owner's approval; it is recoverable from git history if
  ever needed.) `bun run build` builds the frontend only (type-check
  first, then Vite); never upload `node_modules/`, `src/`, or any
  `*.db` file to the hosting account.

> Replace `your-domain.example` with the real domain everywhere below.
> Do the first deployment in this order: database → backend `.env` →
> frontend upload → SSL/force-HTTPS → first admin → checks. Do not create
> the first admin before HTTPS works, so the password is never sent over
> plain HTTP.

---

## 1. Server requirements

- PHP **8.2 or newer** (8.1 minimum; use the newest 8.x the host offers)
  with extensions: `pdo_mysql`, `mbstring`, `json`, `openssl`,
  `fileinfo`, **`gd`** and **`exif`**. `gd` re-encodes uploaded product
  images (which strips EXIF/GPS metadata) and `exif` reads the photo
  orientation first; without them uploads lose that protection, so
  treat both as required, not optional.
- PHP `exec()` must **not** be in `disable_functions`, and the
  **`mysqldump`** command-line tool must be installed and callable by
  the PHP/cron user — `scripts/backup.php` shells out to it (step 9).
  If backup encryption is enabled (`BACKUP_ENCRYPTION_PASSPHRASE`),
  the **`openssl`** command-line tool is also required. Note these are
  separate from the PHP `openssl` extension above: a host can have the
  extension and still lack the CLI binary, and then encrypted backups
  fail while the site itself looks fine.
- PHP ini minimums (P-21; hPanel *PHP Configuration* / cPanel
  *MultiPHP INI Editor* — shared-host defaults are often below these
  and the failure is silent: uploads just "fail"):
  `upload_max_filesize` **≥ 8M** and `post_max_size` **≥ 16M** (the app
  accepts product/proof images up to 5 MB; `post_max_size` must exceed
  `upload_max_filesize` plus the rest of the form, or PHP discards the
  whole request), `memory_limit` **≥ 256M** (GD re-encoding a large
  phone photo and the backup script both spike memory),
  `max_execution_time` **≥ 120** and `max_input_time` **≥ 120**
  (slow-connection 5 MB uploads and `mysqldump` backups),
  `max_input_vars` **≥ 3000** (large bulk-price / opening-balance
  forms). Verify with the pre-flight command below; if the host caps
  any value below these minimums, pick another plan/host before buying.
- MySQL 8+ or MariaDB 10.5+, one database + one user with ALL PRIVILEGES
  on that database only.
- Apache/LiteSpeed with `mod_rewrite` and `.htaccess` enabled
  (Hostinger and cPanel shared hosting both qualify).
- An SSL certificate for the domain (free Let's Encrypt / AutoSSL).

**Pre-flight check (do this before uploading anything).** In hPanel /
cPanel PHP settings confirm the version and every extension above is
enabled. With shell access (Hostinger *Advanced → SSH Access*, cPanel
*Terminal*), also run:

```bash
php -v
php -m | grep -iE 'pdo_mysql|mbstring|openssl|fileinfo|gd|exif'
php -r "echo function_exists('exec') ? 'exec OK' : 'exec DISABLED', PHP_EOL;"
php -r "foreach (['upload_max_filesize','post_max_size','memory_limit','max_execution_time','max_input_time','max_input_vars'] as \$k) echo \$k, '=', ini_get(\$k), PHP_EOL;"
command -v mysqldump openssl
```

All six extensions must print, `exec OK` must print, and both binary
paths must print. No shell access: ask the host's support to confirm
`gd`, `exif`, `exec()` and `mysqldump` in writing before buying — a
plan without them cannot run image uploads safely or the backup
script at all, and that only surfaces later if nobody checks now.

**Hostinger (hPanel):** Websites → Dashboard for the domain →
*Advanced → PHP Configuration* to pick the PHP version and enable
extensions. File Manager, MySQL Databases, SSL and Cron Jobs are in the
same dashboard sidebar.

**cPanel:** *Select PHP Version* (or MultiPHP Manager) for PHP version +
extensions, *MySQL Database Wizard*, *File Manager*, *SSL/TLS Status*,
*Cron Jobs*.

## 2. Build the frontend (on your own computer)

This repo's only lockfile is **`bun.lock`** — build with Bun so the
exact locked dependency versions are used:

```bash
bun install --frozen-lockfile
bun run build        # tsc --noEmit (type-check) && vite build -> dist/
```

- If `bun install --frozen-lockfile` fails because `package.json`
  changed since `bun.lock` was last refreshed (dependencies added or
  removed), run plain `bun install` once, confirm the build passes,
  and commit the refreshed `bun.lock` together with `package.json`.
  After that, `--frozen-lockfile` works again. Never hand-edit
  `bun.lock`.
- `bun run build` fails if TypeScript finds a type error — fix the
  error; do not bypass it by running `vite build` directly, or the
  deployed bundle is not the type-checked one.
- npm is only a fallback if Bun is unavailable: `npm install` ignores
  `bun.lock`, resolves fresh versions that may differ from the locked
  ones, and creates a `package-lock.json` (git-ignored — do not commit
  it). Prefer Bun for any build that goes to the client.
- All `package.json` dependencies are frontend/build only; the legacy
  Node dependencies (`express`, `bcryptjs`, `tsx`, `esbuild`,
  `@types/express`, `@types/bcryptjs`) were removed together with
  `server/`. None of `node_modules/` is uploaded (step 4).

- Single-domain setup (recommended, API on the same domain): build with
  **no** `VITE_API_BASE_URL` set. The app calls `/api/...` on its own
  origin.
- Only if the API really lives on another origin (e.g.
  `https://api.your-domain.example`), set it **before** building — Vite
  bakes it into the bundle, changing it later needs a rebuild:

  ```bash
  VITE_API_BASE_URL=https://api.your-domain.example bun run build
  ```

  (The variable is `VITE_API_BASE_URL`; there is no `VITE_API_URL`.)
- `dist/` must contain `index.html`, `assets/`, `images/` and `.htaccess`
  (Vite copies `public/.htaccess` automatically — if `.htaccess` is
  missing from `dist/`, stop and fix that before uploading; without it
  `/api/*` and page refreshes break).

## 3. Create the database and import the schema

**Hostinger:** hPanel → *Databases → MySQL Databases* → create database +
user, grant ALL PRIVILEGES, note the full prefixed names
(e.g. `u123456789_pos`).

**cPanel:** *MySQL Database Wizard* → database, user, ALL PRIVILEGES.
Names get the account prefix (e.g. `cpaneluser_pos`).

**Before importing — empty-database checklist (DB-01):**

- [ ] The database was **just created for this install** and is not the
      live/client database under a similar name. Check the full
      prefixed name character by character.
- [ ] In phpMyAdmin the selected database shows **no tables** (run
      `SHOW TABLES;` — expect an empty result). If any table exists,
      stop: this is not a fresh empty database.
- [ ] If there is *any* doubt that the database might hold data, take
      a **backup first** (step 9 / phpMyAdmin *Export*) and only then
      decide. A backup taken after a wrong import is worthless.
- [ ] Import without error-skipping: never `mysql --force`, never
      phpMyAdmin options that continue/skip past errors — the guard
      below stops the import by raising an error, and it must be
      allowed to stop it.

Then open **phpMyAdmin**, select the new database, *Import* tab, and
import from your computer, in this order:

1. `php-backend/database.sql` — all tables. A fresh install already
   includes and records **migrations 001-052** in `schema_migrations`;
   do **not** import the individual files in `php-backend/migrations/`
   on a fresh install.
2. `php-backend/seed.sql` — clean fresh-start seed: roles, one main
   branch, categories/subcategories, walk-in customer, neutral settings.
   **No users, no demo products/stock/balances.**

Never import `php-backend/seed-demo.sql` into a client database — it is
demo data for disposable test databases only.

> **⚠️ `database.sql` is a fresh-install file, never an update.**
> After its guard it runs `DROP TABLE IF EXISTS` for every business
> table. The **fresh-install guard (DB-01)** at the top of the file
> checks, before the first `DROP`, whether any of those tables
> already contains rows; if data is found the import **aborts** with
> an error naming
> `ABORT_existing_data_found_do_not_reimport_database_sql` and nothing
> is dropped. A fresh empty database (or a schema-only retry whose
> tables are all still empty, before `seed.sql` ran) imports
> normally. If the guard aborts: **stop** — you selected a database
> with data. Use migrations to update it (step 8) or a backup to
> restore it (step 9). Only if you truly mean to wipe it: back it up
> first, then drop and recreate the whole database yourself and
> import into the empty database. Never edit out the guard, and
> never re-import over live data hoping the guard saves you — it is
> a safety net, not a workflow. Re-running `seed.sql` is safe for
> settings (existing values are kept, only missing keys are
> inserted), but it is still a fresh-install file; there is no
> reason to re-run it on live.

## 4. Upload files (exact layout)

Upload the **contents** of `dist/` (not the `dist` folder itself) plus
the `php-backend/` folder, so the account looks like:

```
public_html/
├── index.html              <- from dist/
├── .htaccess               <- from dist/ (SPA fallback + /api rewrite)
├── assets/                 <- from dist/
├── images/                 <- from dist/ (storefront product pictures)
└── php-backend/
    ├── index.php           <- API entry point
    ├── .htaccess           <- blocks config/.env/SQL/migration scripts
    ├── .env                <- you create this in step 5 (not in git)
    ├── config/  controllers/  core/  migrations/  scripts/
    └── uploads/            <- product images, must be writable (step 6)
```

Rules:

- Upload with File Manager (zip → extract is fastest) or FTP/SFTP.
  **Extracting a zip overwrites `.htaccess` files** — after any
  re-upload, confirm both `.htaccess` files above still exist, then test
  a form submission (login), not just page loads. A redirect/rewrite
  mistake can silently drop POST bodies while pages look fine.
- Do not upload: `src/`, `node_modules/`, `test_e2e.py`,
  `hardware_store.db`, backup `.sql` dumps, or your local `.env` from
  the repo root.
- `database.sql`, `seed.sql`, `seed-demo.sql` and `migrate.php` are
  blocked by `php-backend/.htaccess`, but safest is to delete them from
  the server copy after import. Keep `migrations/` and
  `migrate_schema.php` (needed for future upgrades; web access to them
  is blocked — see step 8).
- Never overwrite `php-backend/.env` or `php-backend/uploads/` when
  uploading an update.
- **Never add `RewriteBase /`** (or any absolute `RewriteBase`) to
  either `.htaccess`. Both files use relative rewrites on purpose:
  Apache's per-directory default base is the folder's own URL prefix,
  so `/api/*`, the SPA fallback and uploaded-image URLs
  (`/php-backend/uploads/<file>`) stay correct with the backend in
  `public_html/php-backend/`, and the backend file also works if the
  backend is ever the document root (`/uploads/<file>`). An absolute
  base silently sends image/API fallthrough requests to the domain
  root (the SPA) while `/api/*` still appears to work.
- **Subfolder deployment (e.g. `example.com/pos/`) is NOT supported**
  (OPS-12). The built frontend calls absolute `/api/*`, `/assets/*`
  and `/images/*` paths (Vite base `/`), so the app must be served
  from a domain or subdomain root (`public_html/` itself, or a
  subdomain's document root). The relative `.htaccess` rewrites do
  not make a `/pos/` prefix work; supporting one would need a Vite
  `base` change plus API/image path changes and a full retest.
- After uploading, confirm the sensitive paths are refused (403, not
  file contents): `/php-backend/.env`, `/php-backend/config/config.php`,
  `/php-backend/database.sql` (if still present),
  `/php-backend/migrate_schema.php`. If any of them downloads or runs,
  stop — an `.htaccess` is missing or `mod_rewrite`/`.htaccess` is
  disabled on the host.

## 5. Backend configuration (`php-backend/.env`)

Create `public_html/php-backend/.env` (copy `php-backend/.env.example`
and edit). This file holds the database password — it must never be
committed to git or shared in chat/screenshots.

```env
APP_ENV=production
DB_HOST=127.0.0.1
DB_PORT=3306
DB_NAME=u123456789_pos
DB_USER=u123456789_posuser
DB_PASS=<the database password>
APP_TIMEZONE=Asia/Karachi
SESSION_LIFETIME=86400
SETUP_TOKEN=<long random value, 32+ characters — see note below>
# Single-domain setup: leave CORS_ORIGINS unset (same-origin is allowed).
# Separate frontend origin only, exact origins, comma-separated, no
# trailing slash, never * :
# CORS_ORIGINS=https://your-domain.example,https://www.your-domain.example
```

Notes:

- In production there is **no fallback** database credential: if
  `DB_NAME`/`DB_USER`/`DB_PASS` are missing the API refuses to start.
- `DB_HOST` on Hostinger/cPanel shared hosting is `127.0.0.1` or
  `localhost` (use the value shown on the MySQL Databases page).
- **`SETUP_TOKEN` is required before the site goes public (SEC-01,
  fail closed).** Generate a long random value (32+ characters, e.g.
  from a password generator) and put it in `.env` *before* anyone
  else can reach the site. While no user account exists, the
  one-time setup form requires this exact value in its **Setup
  Token** field. If `SETUP_TOKEN` is unset or shorter than 32
  characters, setup is **disabled entirely** (the form shows
  "Initial setup is disabled on this server…" and
  `POST /api/auth/setup` returns 503) — a forgotten token can no
  longer let the first visitor claim the first ADMIN account; it
  only blocks setup until you set a proper token and reload.
  Wrong-token guesses are throttled per IP. After the first ADMIN
  is created (step 10), remove the `SETUP_TOKEN` line (or rotate
  the value): setup is permanently disabled once any user exists,
  so the token must not stay in `.env` longer than needed. Never
  commit the real value or share it in chat/screenshots. Only an
  explicit local/dev install (`APP_ENV=local`) may leave it unset;
  unset `APP_ENV` counts as production.
- **`CNIC_ENCRYPTION_KEY` — hawala CNIC encryption at rest
  (SEC-03, migration 031).** Receiver CNICs are identity documents;
  with this key set they are stored as AES-256-GCM ciphertext
  (plus a keyed lookup hash), so database backups no longer
  contain readable CNICs. Generate a 32-byte key once:
  `php -r "echo base64_encode(random_bytes(32)), PHP_EOL;"` or
  `openssl rand -base64 32` (64 hex characters also work), and put
  it in `.env` as `CNIC_ENCRYPTION_KEY=<value>`. **Key management
  is the operator's decision and responsibility:**
  - **Back the key up separately from the database backups**
    (password manager), before recording any CNIC. **Losing the
    key makes every encrypted CNIC permanently unrecoverable** —
    there is no reset, and support cannot decrypt them.
  - Never commit the key to git or share it in chat/screenshots.
    Anyone with the key **and** a database backup can read the
    CNICs, so the two must never travel together.
  - Do not change/rotate the key once CNICs are encrypted: rows
    encrypted under the old key become unreadable (shown masked).
    There is no rotation tool yet.
  - Order matters on an existing database: set the key, run
    migration 031 (step 8), then encrypt existing plaintext rows
    with `php php-backend/scripts/encrypt-cnic.php` (dry run
    first; `--apply` after a backup). New writes encrypt
    automatically; old plaintext rows stay readable until then.
  - **If the key is left unset, CNIC writes are refused**
    (fail-closed, M-05b, Abbas decision 2026-12-31): recording a
    hawala receiver/direct CNIC returns a clear 503 and nothing is
    stored, instead of silently saving plaintext. Existing
    plaintext rows stay readable. Local/demo installs may
    explicitly opt out with `ALLOW_PLAINTEXT_CNIC=1` in `.env`
    (never production; migration status warns loudly while it is
    set). Production must have the key set from day one.
  - A key that is set but invalid (not 32 bytes) refuses CNIC
    writes with a clear error instead of silently storing
    plaintext. Fix the value; do not work around it by unsetting
    the key on a server that already has encrypted CNICs.
- `migrate_schema.php` is CLI-only: no key or token enables web
  access to it, and `php-backend/.htaccess` blocks it as a second
  layer. Use the CLI runner or the ADMIN-only migration API route
  (step 8).
- Copying `.env.example` as-is must leave `CORS_ORIGINS` commented
  out (the example origin is a placeholder, not a real setting). If
  your `.env` has an active `CORS_ORIGINS=...example.com` line,
  comment it out for the single-domain setup.

Verify the API before continuing — **two** checks, because the first
one does not touch the database:

```
https://your-domain.example/api/health
-> {"success":true,"data":{"status":"healthy"}}
```

`/api/health` only proves PHP runs and the `/api/*` rewrite reaches
`php-backend/index.php`; it returns healthy even with wrong database
credentials. Prove the database connection separately:

```
https://your-domain.example/api/auth/setup-status
-> {"success":true,"data":{"setup_required":true,"setup_token_required":true,"setup_blocked":false,"setup_blocked_reason":null}}   (fresh install)
   setup_blocked must be false in production: true means SETUP_TOKEN
   is unset or shorter than 32 characters and setup is fail-closed
   disabled (SEC-01) — stop, set a proper SETUP_TOKEN in .env, and
   re-check before continuing. The token itself is never exposed.
```

If health is fine but setup-status errors (500), the problem is the
database name/user/password/host in `php-backend/.env` or the schema
import (step 3) — not the `.htaccess`.

## 6. Uploads permissions

`public_html/php-backend/uploads/` must be writable by PHP:
permissions **755** (775 if the host runs PHP as a different group).
Never 777. In File Manager: right-click `uploads` → Permissions.
Uploaded product images live here and are **not** in the database dump —
back this folder up separately (step 9) and preserve it on updates.
They are served at `https://your-domain.example/php-backend/uploads/<file>`
(the API returns that URL; `/uploads/...` without the `php-backend`
prefix is the frontend app, not the image). The API derives that
prefix from its own script path, so the same code returns
`/uploads/<file>` if the backend is ever the document root — provided
neither `.htaccess` gains an absolute `RewriteBase` (step 4). (A
whole-app subfolder prefix such as `/pos/` is not a supported layout;
see step 4.) Leave
`UPLOAD_URL` unset for these layouts — set it in `php-backend/.env`
only if uploads are served from another path or a CDN. Only
jpg/png/webp/gif files are served from `uploads/`; a missing or
non-image upload returns a plain 404 (never the app HTML, never
executed as a script). After the first product image upload, open the
image URL in the browser and confirm the picture itself displays —
if you see the POS login/storefront instead, the URL prefix or an
`.htaccess` is wrong (step 13).

**Hawala proof pictures (P-22):** the deployment package must include
`php-backend/uploads/proofs/` containing its own `.htaccess`
(deny-all) and an empty `index.html` — both ship in the repo. Proof
pictures are private payment screenshots served only through the
ADMIN-only API endpoints; if a zip/upload drops the dotfile
`.htaccess` (some tools hide dotfiles), recreate it from the repo
before go-live and confirm
`https://your-domain.example/php-backend/uploads/proofs/` returns
403/404, never a listing or a picture. Preserve this folder (and its
guard files) on updates like the rest of `uploads/`, and include it
in the separate uploads backup.

## 7. SSL and force HTTPS

1. Install the free certificate:
   - Hostinger: hPanel → *Security → SSL* → install Let's Encrypt for the
     domain (and `www`), wait until it shows Active.
   - cPanel: *SSL/TLS Status* → Run AutoSSL, wait for the green lock.
2. Turn on the host's force-HTTPS switch:
   - Hostinger: *Websites → Dashboard → SSL → Force HTTPS* (or
     *Advanced → Force HTTPS* depending on plan).
   - cPanel: *Domains* → Force HTTPS Redirect = On.
3. The shipped root `.htaccess` already contains a **GET/HEAD-only**
   HTTPS redirect as a safety net for typed/bookmarked `http://` page
   links. It never redirects POST/PUT/DELETE (a blanket 301 drops
   request bodies — login and inquiry forms would silently fail while
   pages load), and it excludes `/.well-known/` (certificate renewal),
   localhost, and requests already HTTPS via a proxy
   (`X-Forwarded-Proto`), so it cannot loop. Keep the panel switch ON
   as well, and always share/link the `https://` address — the
   GET-only rule does not protect a form submitted to an `http://`
   address. Do not replace it with a blanket all-methods redirect.
4. Test after enabling: open `http://your-domain.example` (must land on
   HTTPS), then log in and submit one form over HTTPS. Also confirm
   `http://your-domain.example/.well-known/` is not redirected (a 404
   there is fine; a redirect breaks certificate renewal).
5. Once the real domain is live, update `index.html` social preview:
   `og:image`/`twitter:image` currently point at the relative
   `/images/products/cement.jpg`; change them to the absolute
   `https://your-domain.example/images/products/cement.jpg` and add
   `og:url`, then rebuild and re-upload `dist/`. Until then
   WhatsApp/Facebook link previews may show no picture. The favicon
   (`/favicon.svg`) needs no domain and works as shipped.

## 8. Migrations and updates (CLI preferred; ADMIN API route exists)

- **Fresh install:** nothing to run; `database.sql` already records
  migrations **001-052**. If you have shell access, confirm:
  `cd ~/public_html/php-backend && php migrate_schema.php --status`
  → `Pending Migrations: 0`.
- **Migration 023 pre-flight (existing databases):** it adds foreign
  keys, CHECKs and uniqueness (one main branch, one OPEN shift per
  cashier, subcategory name per category). Nothing is deleted or
  rewritten; if legacy rows violate a rule the migration stops loudly
  naming the constraint; fix those rows and rerun (applied
  statements are skipped). Check first in phpMyAdmin:
  `SELECT COUNT(*) FROM branches WHERE is_main = 1;` (must be 1),
  duplicate OPEN shifts per cashier, duplicate subcategory names per
  category (queries are in the migration file header).
- **Schema shape verification (DB-02):** `--status` (and every
  migration run) also verifies the actual tables/columns/types
  against `information_schema` for the applied migration set and
  prints `Schema Shape Check: OK (...)` or `[SCHEMA]` lines naming
  each missing/wrong-shape table or column. "Applied" alone is not
  proof: a pre-existing wrong-shape table is skipped by
  `CREATE TABLE IF NOT EXISTS`, not fixed. Verification never
  drops or alters anything — if it reports mismatches, stop, back
  up, and fix the named table/column manually before going live.
- **Migration 049 (Riyal sale profit snapshot, R-03):** adds the
  cost/profit snapshot columns to `riyal_transactions` and
  backfills legacy ACTIVE sales by replaying each branch's
  moving-average Riyal pool in recording order, so a sale's
  profit is locked at sale time and later receipts never restate
  it. Nothing else is rewritten; re-running is safe (only NULL
  snapshots are filled).
- **Migration 031 (CNIC encryption, SEC-03):** widens the hawala
  CNIC columns and adds lookup-hash columns; it rewrites no data.
  Set `CNIC_ENCRYPTION_KEY` first (step 5), run migrations, then
  `php scripts/encrypt-cnic.php` (dry run) and
  `php scripts/encrypt-cnic.php --apply` to encrypt CNICs recorded
  before the key existed. Without a key, 031 is harmless and CNICs
  stay plaintext (status warns in production).
- **Updating an existing live database:** back up first (step 9), upload
  the new `php-backend/` (preserving `.env` and `uploads/`), then run
  pending migrations from the command line only:

  ```bash
  cd ~/public_html/php-backend
  php migrate_schema.php --status   # see what is pending
  php migrate_schema.php            # apply pending migrations
  php migrate_schema.php --status   # must show 0 pending
  ```

  Shell access: Hostinger *Advanced → SSH Access* (plan-dependent);
  cPanel *Terminal* if enabled. CLI is the preferred route because
  its output is visible and it does not depend on the web stack.
- **A browser migration route does exist** (this guide previously
  said otherwise): `GET /api/system/migrations` (status) and
  `POST /api/system/migrations/run` (apply pending), both requiring a
  signed-in **ADMIN** session — cashier/anonymous calls are refused.
  Use it only as the no-shell fallback: back up first (step 9), sign
  in as ADMIN over HTTPS, run it once, then confirm the status route
  reports nothing pending. There is no UI button for it; it is an API
  call, so prefer CLI whenever shell access is available.
- Opening `php-backend/migrate_schema.php` directly in a browser is
  **not** a route: the script is CLI-only and refuses every web
  request (403), and `php-backend/.htaccess` blocks it as a second
  layer. Do not remove either block to work around it.
- `migrate.php` is a one-time legacy SQLite→MySQL script that truncates
  tables. It is CLI-only by design and must **never** be opened in a
  browser or left reachable on the server; a fresh MySQL install does
  not need it at all.
- There is no browser-run **backup** endpoint; backups are CLI/cron
  only (step 9). Never "update" a live database by re-importing
  `database.sql` — it drops every table (step 3 warning).

## 9. Backups (mysqldump) and restore

Daily database backup via the bundled CLI script (reads credentials
from `php-backend/.env`, password never appears in the process list):

```bash
php ~/public_html/php-backend/scripts/backup.php
```

- With no argument the script writes to `~/backups`, **outside**
  `public_html` on purpose — dumps contain full business data and
  must never be web-accessible or committed. An explicit directory
  argument (or `BACKUP_DIR` in `php-backend/.env`) may override it,
  but the script **refuses** any directory inside the web root
  (`public_html`, the backend folder, `DOCUMENT_ROOT`).
- The backup directory is kept at permissions **700** and each dump
  at **600**. After each successful backup the script prunes this
  database's dumps older than **14 days** in that directory, so the
  daily cron keeps a rolling 14 days without filling the account.
- Every dump gets a **SHA-256 checksum sidecar** next to it
  (`<dump>.sql.sha256`, also 600, pruned together with its dump).
  The sidecar proves the dump file is intact and unmodified; it is
  **not encryption**.
- **Backup encryption is required in production (SEC-04):** set
  `BACKUP_ENCRYPTION_PASSPHRASE` (16+ characters, long random value;
  `BACKUP_PASSPHRASE` alias accepted) in `php-backend/.env` and each
  dump is encrypted to `<dump>.sql.enc` (AES-256-CBC/PBKDF2 via
  openssl) with the plain dump deleted, plus a
  `<dump>.sql.enc.hmac` sidecar (HMAC-SHA256 over the ciphertext,
  encrypt-then-MAC) and the `.sha256` sidecar covering the `.enc`
  file. Without a passphrase the script **refuses to run** in
  production; `BACKUP_ALLOW_PLAINTEXT=1` is the explicit opt-out
  for plain-SQL dumps (loud WARNING every run, keep only in
  access-controlled/encrypted storage). **Separated key:** keep a
  copy of the passphrase in a password manager, **separately from
  the backups and from this server** — a passphrase that only
  lives in this `.env` does not protect dumps if the server is
  compromised, and without the passphrase the backups cannot be
  restored. Copy `.enc` + `.sha256` + `.hmac` off-server together.
  Before a restore, verify (checksum + HMAC) and then decrypt,
  with the passphrase exported in the environment:
  `BACKUP_ENCRYPTION_PASSPHRASE=... php backup.php --verify <dump>.sql.enc`
  then
  `openssl enc -d -aes-256-cbc -pbkdf2 -iter 200000 -in <dump>.sql.enc -out <dump>.sql -pass env:BACKUP_ENCRYPTION_PASSPHRASE`
  Test one decrypt + restore before relying on it.
- Schedule it: hPanel *Advanced → Cron Jobs* / cPanel *Cron Jobs*,
  daily (e.g. 02:30), command as above (use the full PHP path the panel
  shows, e.g. `/usr/bin/php`, if plain `php` is not found).
- Copy one dump **and its `.sha256` (and `.hmac`) sidecars** off-server weekly (the
  14-day prune is local rotation, not an archive), and also copy
  `php-backend/uploads/` (images are not in the dump).
- Manual equivalent if needed (note: a hand-made dump has no sidecar
  until you create one — the `sha256sum` line below):

  ```bash
  mysqldump --single-transaction --routines --triggers \
    -h 127.0.0.1 -u DB_USER -p DB_NAME > ~/backups/pos-$(date +%F).sql
  cd ~/backups && sha256sum pos-$(date +%F).sql > pos-$(date +%F).sql.sha256
  ```

**Verify + test-restore** (monthly, into a *disposable/scratch*
database — never learn this during a real incident, and never
restore straight over live to "test"):

1. Verify the checksum first (no DB credentials needed; exit code 0
   means intact, anything else means do not restore that dump):

   ```bash
   php ~/public_html/php-backend/scripts/backup.php --verify ~/backups/<dump>.sql
   # equivalent without PHP, from inside the backup directory:
   cd ~/backups && sha256sum -c <dump>.sql.sha256
   ```

2. Create a scratch database (hPanel/cPanel MySQL page, e.g.
   `pos_restore_test`) — it must be empty and disposable.
3. Restore the verified dump into the scratch database only:

   ```bash
   mysql -h 127.0.0.1 -u DB_USER -p pos_restore_test < ~/backups/<dump>.sql
   ```

   or phpMyAdmin → select the scratch database → Import.
4. Compare table list and row counts (users, sales, customers,
   products) with live; they should match the dump's date.
5. Drop the scratch database when done.

Restoring over the live database is a last resort: verify the
checksum (step 1 above), take a fresh backup of the current state
first, put the shop in maintenance (nobody selling), restore, then
run `php migrate_schema.php --status`.

## 10. First administrator and opening setup

There are **no default credentials**. While no user exists, the login
screen shows a one-time **Create Administrator Account** form.

1. Open `https://your-domain.example`, create the owner ADMIN account
   (strong password, min. 10 characters), entering the `SETUP_TOKEN`
   value from `php-backend/.env` in the form's **Setup Token** field
   (step 5). The form disables itself permanently afterwards
   (`POST /api/auth/setup` returns 409 once any user exists) — so do
   this immediately after deployment, before sharing the link. Then
   remove the `SETUP_TOKEN` line from `.env` (or rotate it); it has
   done its job and must not stay there.

> **Password length (BE-11):** new passwords need at least **10 characters**
> and are capped at **72 bytes** (bcrypt
> silently ignores anything past 72 bytes, so longer ones are now rejected
> with a clear message instead of being quietly truncated; multibyte
> characters count as more than one byte). Anyone whose existing password
> is longer than 72 bytes can still log in, but only its first 72 bytes
> ever mattered — **rotate it** (change password, or ADMIN reset) to a
> password within the limit, and do the same for any password that shared
> that 72-byte prefix.

2. Sign in → **Settings**: real store name, address and phone
   numbers (the seed is neutral on purpose, with the phone fields
   blank). **Primary Phone is the shop's WhatsApp number**: it drives
   the floating WhatsApp button and the storefront inquiry chat;
   Secondary Phone is the second WhatsApp/contact number. Set both
   before sharing the link — while they are blank the storefront
   falls back to numbers built into the frontend, which may not be
   the numbers the client wants customers to reach.
3. **Users Management**: create cashier accounts, each assigned to their
   branch (cashiers cannot switch branches).
4. Opening data, in order: branches → products with per-branch opening
   stock + cost → customers + ADMIN Opening Udhaar (leave the original
   date blank if unknown — never invent a date) → suppliers + Opening
   Payable → opening cash/bank per branch.

## 11. Public storefront and floating WhatsApp button

- Logged-out visitors see the public storefront: product picture + name
  cards only. Prices, stock, cost and purchase data are not sent to
  logged-out visitors — verify this after deployment in a private/
  incognito window (items must show; prices must not).
- The floating green WhatsApp button (bottom-right) and the inquiry
  drawer open a `wa.me` chat with the shop number from **Settings →
  Primary Phone** (Secondary Phone for the second number) — changing
  the number is a Settings edit, no redeploy needed. The frontend
  only supplies built-in fallback numbers while those Settings fields
  are blank, so after deployment tap the button and confirm it opens
  the number set in Settings; if it opens a different number, the
  Settings fields were left blank (step 10).
- Submit one test inquiry from the storefront and confirm it reaches
  the shop (this also proves POST forms survive the HTTPS/.htaccess
  setup).

## 12. Post-deploy checklist

- [ ] `https://your-domain.example/api/health` → healthy (PHP +
      rewrite only; does not prove the database)
- [ ] `https://your-domain.example/api/auth/setup-status` → success
      response (proves the database connection and schema)
- [ ] `/php-backend/.env`, `/php-backend/config/config.php` and
      `/php-backend/migrate_schema.php` → 403, not contents
- [ ] HTTP redirects to HTTPS; login works over HTTPS
- [ ] First ADMIN created with the SETUP_TOKEN; setup form no longer
      appears and the `SETUP_TOKEN` line is removed/rotated in `.env`
- [ ] Cashier created, branch-assigned, can log in and open a shift
- [ ] One cash sale with change, one khata payment, one bill print
- [ ] Paint Card Claims (migration 025): with a shift open, record one
      test card return (Rs. 100/150/200/500 only) and confirm the
      drawer expected cash drops by that amount and the company claim
      shows as outstanding; void the test return as ADMIN
- [ ] Hawala Hundi (migrations 027–030): create one test order with a
      receiver, tick the receiver Paid with a CNIC, confirm the drawer
      expected cash drops and the receipt prints; a cashier must see
      the CNIC masked. Void/untick the test entries as ADMIN
- [ ] Daily branch report figures look right (including paint/hawala
      cash for the day)
- [ ] Loading/Unloading (migration 036): bill with a loading fee shows
      the fee outside sale/profit; mazdoor payment drops drawer cash;
      Balance Payable is billed-fee basis
- [ ] Hawala assistant form (migrations 037/040): create link + PIN,
      submit one test entry, it lands in Pending Requests, ADMIN
      approve creates the order; duplicate submit creates one request
- [ ] General Udhaar (migration 038): ADMIN gives/repays test udhaar,
      dashboard Today's Sales cut and add-back are correct, cashier
      sees actual sales only
- [ ] Paint Card cashier cap: cashier claims stop at Rs. 5,000/day,
      ADMIN uncapped; card number optional, duplicate numbered card
      blocked
- [ ] Expense reversal (migration 039): voiding an expense dates the
      reversal on the void day, history is not restated
- [ ] Product image upload works (`uploads/` writable) and the image
      opens at `/php-backend/uploads/<file>`
- [ ] Public storefront logged-out: items show, no prices/stock
- [ ] Floating WhatsApp button opens the Settings → Primary Phone
      number (not a built-in fallback); test inquiry submitted
      successfully
- [ ] Page refresh on an inner route (e.g. `/sales`) does not 404
- [ ] `php migrate_schema.php --status` → 0 pending (001-052 applied)
- [ ] Riyal profit (migration 049): receive 100 Riyal @ Rs. 73,
      sell 100 @ Rs. 74 (profit +Rs. 100), then receive 100 @
      Rs. 80 — the sale and Total Riyal Profit still show +Rs. 100
- [ ] Fingerprint login (migration 048): ADMIN registers own device in Settings over HTTPS; cashiers cannot use it, password remains fallback
      and `Schema Shape Check: OK` (DB-02; any `[SCHEMA]` line means
      stop and fix the named table/column manually, backup first)
- [ ] CNIC encryption (SEC-03/M-05b): `CNIC_ENCRYPTION_KEY`
      set in `.env` **and backed up separately from database
      backups** (losing it makes encrypted CNICs unrecoverable);
      `ALLOW_PLAINTEXT_CNIC` NOT set in production (without the
      key, CNIC writes are refused); if a key was set on an
      existing database, `scripts/encrypt-cnic.php --apply` has
      been run after a backup
- [ ] Pre-flight (step 1) re-checked on the live account: `gd`/`exif`
      extensions enabled, `exec()` allowed, `mysqldump` and `openssl`
      CLI callable
- [ ] Backup script run once by hand; encrypted dump (`.sql.enc`,
      passphrase set and copied to a password manager) + `.sha256`
      and `.hmac` sidecars
      exist outside `public_html` (default `~/backups`, permissions
      700/600, 14-day prune active); `backup.php --verify <dump>`
      passes; cron scheduled; one restore tested into a disposable
      database
- [ ] `seed-demo.sql` / `migrate.php` / SQL dumps not reachable on server

## 13. Troubleshooting

- **"Unauthorized" right after login:** the `Authorization` header is
  being stripped. Confirm `php-backend/.htaccess` (and the root
  `public_html/.htaccess` from `dist/`) exists with the
  `SetEnvIf Authorization "(.*)" HTTP_AUTHORIZATION=$1` line — that
  line is what forwards the header. **`CGIPassAuth On` must stay
  commented out / disabled as shipped**: on LiteSpeed (Hostinger) that
  directive returns **403 for the whole site**, which is why the
  shipped `.htaccess` files disable it. Do not "fix" a login problem by
  enabling it; only enable it if the host is plain Apache CGI *and*
  the host's own documentation says to. Zip extraction can overwrite
  `.htaccess` — see step 4.
- **404 on `/api/...` or on page refresh:** root `.htaccess` missing or
  `mod_rewrite` off. Confirm `public_html/.htaccess` came from `dist/`.
- **Storefront shows 0 items logged out, POS works logged in:** the
  deployed backend/frontend are from different versions — redeploy both
  from the same commit and hard-refresh.
- **Login button does nothing / network error in console:** frontend was
  built with a wrong `VITE_API_BASE_URL`, or `CORS_ORIGINS` does not
  list the exact frontend origin (scheme + host, no trailing slash).
  Single-domain builds must have no `VITE_API_BASE_URL`.
- **Database connection error:** wrong prefixed DB name/user, or
  `DB_HOST` should be `localhost` instead of `127.0.0.1` on this host.
  Check `php-backend/.env` values against the MySQL Databases page.
- **Image upload fails:** `uploads/` permissions (755/775, step 6) or
  PHP `upload_max_filesize`/`post_max_size` too small (PHP Configuration
  page in hPanel / MultiPHP INI Editor in cPanel).
- **Uploaded image shows the POS/storefront or a broken icon:** open
  the image URL directly. It must be
  `/php-backend/uploads/<file>` and return the picture. The app HTML
  instead means a wrong prefix or an absolute `RewriteBase` crept
  into an `.htaccess` (step 4); a plain 404 means the file is not in
  `php-backend/uploads/` or is not jpg/png/webp/gif. Do not "fix" it
  by setting `UPLOAD_URL` to `/uploads` — that path is the frontend.
- **`/api/health` healthy but login/setup fails:** health does not
  check the database (step 5). Check `/api/auth/setup-status`, then
  the `DB_*` values in `php-backend/.env` and the schema import.
- **White page after update:** check the host error log (hPanel
  *Advanced → Error Log* / cPanel *Errors*), confirm PHP version is
  still 8.2+, and that `.env`/`uploads/` survived the upload.
