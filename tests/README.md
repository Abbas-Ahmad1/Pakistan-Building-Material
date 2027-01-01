# Tests

Three layers, each covering what the others cannot. Nothing here runs
against production data: the PHP checks touch no database at all, and
both database suites require a disposable database.

## 1. `tests/high9_checks.php` — in-repo, no packages, no database

```powershell
php tests\high9_checks.php   # Windows / laptop
php tests/high9_checks.php   # Linux / macOS
echo $LASTEXITCODE           # PowerShell: 0 = all passed, 1 = failure
```

Requires only PHP 8 CLI. It asserts, and exits non-zero on any failure:

- **SEC-01 (unit):** `AuthController::setupConfigurationError()` over a
  17-case matrix — production/unset/staging `APP_ENV` with a missing,
  blank, or <32-character `SETUP_TOKEN` is refused; ≥32 characters is
  allowed; explicit `APP_ENV=local/development/dev` without a token is
  allowed; refusal messages name the fix.
- **SEC-01 (wiring, static):** `setup()` returns 503 on misconfiguration,
  the token is still `hash_equals`-compared, `setup-status` exposes
  `setup_blocked`/`setup_blocked_reason`, setup still 409s once a user
  exists, and `Login.tsx` renders the blocked reason and disables submit.
- **DB-01 (static):** the `database.sql` fresh-install guard sits before
  the first `DROP TABLE`, uses no `DELIMITER` (phpMyAdmin/mysql/PDO
  importers all accept it), and its checked-table list is **exactly** the
  61 tables the file drops (parsed from the file, so adding a table
  without guarding it fails this script); the 2 migration-bookkeeping
  tables are neither dropped nor checked; the 63 `CREATE TABLE`s and the
  recorded migrations match `php-backend/migrations/` on disk (001–052).
- **Docs:** deployment checklist, guard abort name, fail-closed setup,
  and the 001–052 range are present and not stale.

Not covered here: the live HTTP setup flow and actually executing the
SQL guard. For the guard, run this against a **disposable** MariaDB/MySQL
database (never a client database):

```sql
CREATE DATABASE pos_guard_test;
```
```bash
mysql pos_guard_test < php-backend/database.sql   # fresh: succeeds, 63 tables
mysql pos_guard_test < php-backend/database.sql   # schema-only retry: succeeds
mysql pos_guard_test < php-backend/seed.sql       # seed roles/branch/settings
mysql pos_guard_test < php-backend/database.sql   # MUST abort:
#   ERROR 1146: Table 'pos_guard_test.ABORT_existing_data_found_do_not_reimport_database_sql' doesn't exist
mysql -e "SELECT COUNT(*) FROM pos_guard_test.roles;"  # still 2: nothing dropped
DROP DATABASE pos_guard_test;
```

## 1b. `tests/med_db_checks.php` — MEDIUM DB/CNIC checks, no database

```powershell
php tests\med_db_checks.php   # Windows / laptop
php tests/med_db_checks.php   # Linux / macOS
```

Requires only PHP 8 CLI (with openssl). It asserts, and exits non-zero
on any failure:

- **SEC-03 (unit):** `CnicCrypto` with no key stores plaintext exactly
  as before (demo behaviour) and warns in production; a base64 or hex
  32-byte key encrypts (AES-256-GCM, fresh IV, `enc:v1:` prefix),
  decrypts, and produces a stable keyed HMAC lookup hash; legacy
  plaintext stays readable; wrong/invalid/missing key fails closed
  instead of returning ciphertext or silently storing plaintext.
- **DB-03 (static):** migration 003's opening-batch INSERT is
  `NOT EXISTS`-guarded and `Migrator` carries the superseded
  statement hash for databases that ran the unguarded text.
- **DB-04 (static):** the database connection executes
  `SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci`.
- **DB-02 (static):** `Migrator::verifySchemaShape()` checks
  `information_schema` and reports `schema_mismatches`/`schema_ok`
  without any DROP/ALTER; CLI `--status` prints the result.
- **Parity/docs (static):** migration 031 and `database.sql` agree
  (widened CNIC columns, hash columns/indexes, 031 recorded),
  `HawalaController` encrypts/decrypts/hashes, `Response` strips the
  hash, and the deployment guide documents key backup/loss.

Not covered here: running migration 031, the DB-02 verifier, or
`scripts/encrypt-cnic.php` against MariaDB/MySQL, and the live Hawala
HTTP flows with a key set — disposable database + laptop suite
(layer 2), including: fresh import → `--status` shape OK; wrong-shape
table (e.g. drop `hawala_payments.receiver_cnic_hash`) → `[SCHEMA]`
mismatch named, nothing auto-fixed; CNIC write/read/masking with and
without `CNIC_ENCRYPTION_KEY`; backfill dry-run then `--apply` twice
(second run changes nothing).

## 1c. `tests/low_be_checks.php` — LOW backend checks, no database

```powershell
php tests\low_be_checks.php   # Windows / laptop
php tests/low_be_checks.php   # Linux / macOS
```

Static assertions for the LOW backend batch: public-GET throttling
(BE-07), branch delete/deactivate guards (BE-08), no 400 responses
left (BE-09), logout/migration audit + module list (BE-10/SEC-11),
bcrypt 72-byte password cap (BE-11), branch-scoped expense
categories + strict expense input (BE-12), transfer pagination/4dp
cost (BE-13), and migration 033 money widening / RESTRICT FKs /
017-index retry / MariaDB migrator codes with `database.sql`
parity (DB-05..DB-08). Executing 033 needs the disposable-database
suite: fresh import, incremental upgrade from 032, duplicate-mobile
database (index skipped + status warning), then merged duplicates
(index added by 033 retry path on a re-run database), and a manual
parent-delete attempt on sale/purchase/shift rows (must RESTRICT).

## 2. Laptop PowerShell suite — Hawala / Paint / storefront-toggle / void

The module-level behavioural coverage for **Hawala Hundi + orders + CNIC,
Paint Card claims/settlements, the storefront-visibility toggle, sale
void, and the other money flows** lives in the PowerShell test scripts on
Abbas's laptop, run against a disposable Docker MySQL database. That
suite is deliberately not committed to this repo (it is tied to the
laptop's Docker setup and disposable credentials), so this README is the
record of where that coverage lives:

- Run it **before every push** that touches backend money/stock code,
  after Abbas has checked the change on the demo (staged verification:
  demo → his check → laptop tests → his explicit push approval).
- Each stage's script imports `database.sql` + seed data into a fresh
  disposable database — which the DB-01 guard allows, because the
  database is empty — then exercises the module endpoints and asserts
  balances/stock/status transitions (e.g. hawala receiver paid only with
  a valid CNIC, paint payout from an open shift, POS-only products absent
  from the storefront, void restoring stock exactly once).
- Record the pass count (e.g. 23/23) in the stage report; a green
  `high9_checks.php` run never substitutes for this suite, and vice versa.

If a module gains a new money path, add its cases to that laptop suite
in the same stage; if the suite is ever moved into the repo, update this
section with the script names and remove this paragraph.

## 3. `test_e2e.py` — HTTP end-to-end (repo root)

Disposable database + `seed-demo.sql` only; credentials come from
`TEST_ADMIN_USERNAME/PASSWORD` and `TEST_CASHIER_USERNAME/PASSWORD`
environment variables (see the file header). It covers login, products,
sales/checkout, khata, purchases, drawer, and reports over HTTP.

Known gap (OPS-07): it has **no Hawala, Paint, storefront-toggle, or
void sections yet** — those are covered by layer 2 above. To extend it,
follow the existing pattern (`api_call` + `record_pass`/`record_fail`,
one numbered section per module, `Idempotency-Key` is added
automatically for POSTs) and keep every section runnable against a
freshly seeded disposable database with an open cash drawer shift.

## Unverifiable claim: PR2-A / B3 (OPS-08)

Earlier work was at some point described as "PR2-A" / "B3" with a
"141/141" test result. **None of that exists in this repo**: no files,
commits, scripts, or results for PR2-A/B3 are present (checked
2026-12-29 master audit), so the claim is **unverifiable and must not
be cited as complete or passing**. If that work is ever recovered,
land the code and its test script in the repo and replace this note
with how to run it; until then, treat PR2-A/B3 as not done.


## CI (Grand Audit P-11)

`.github/workflows/ci.yml` runs on push to `main` and on pull requests:
frontend build, PHP lint over `php-backend/` + `tests/`, the static
`tests/*_checks.php` suites, and a fresh MariaDB install
(`database.sql` + `seed.sql`, recorded migrations must equal migration
files on disk, fresh-install guard must abort a re-import over seeded
data). First run happens on GitHub after the workflow is pushed.
Combined laptop regression: `tests/run-combined-v1.ps1` (historical
entry; batch runners in chat are the current per-stage gate).
