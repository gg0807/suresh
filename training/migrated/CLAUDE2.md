# CLAUDE2 — Verified Request Trace (Exercise 02, Task 3)

## Request: `GET /public/patients.php?q=Chua&status=pending`

- **User:** `admin_sunrise` (`tenant_id = 1`)
- **Code baseline:** `v5.7.2-legacy` (PHP 5.6)
- **Target:** PHP 8.3 + PDO, `medcare_php8_XX`
- **Method:** read-only trace. No code was modified. Every `file:line` below was checked against the source.

---

## Step 0: How the session was created (login, before this request)

| # | file:line | What happens | PHP 8.3 / security note |
|---|---|---|---|
| 0.1 | `public/index.php:6-7` | Loads `config.php`, then `auth.php` | none |
| 0.2 | `public/index.php:49-50` | The login form is pre-filled with `admin_sunrise` / `password123` | **Security:** default credentials appear in the HTML |
| 0.3 | `public/index.php:17-18` | On POST, calls `authenticate_user($_POST['username'], $_POST['password'])` | `$_POST['password']` is read without `isset`, so a missing field warns on 8.x |
| 0.4 | `includes/auth.php:14-21` | `db_escape()` the username, take `md5($password)`, and build the SQL by string concatenation | **Security:** unsalted MD5 (coding-standards §5). **PHP 8.3:** `db_escape` → `mysql_*` is a fatal |
| 0.5 | `includes/auth.php:23-25` | `mysql_num_rows` / `mysql_fetch_assoc` | **PHP 8.3:** fatal (the extension was removed in 7.0) |
| 0.6 | `includes/auth.php:26-30` | Stores `user_id=1`, `tenant_id=1`, `username`, `full_name` and `role` in `$_SESSION` | **Security:** no `session_regenerate_id()` after login (session fixation) |
| 0.7 | `includes/auth.php:32` | `UPDATE users SET last_login` | none |
| 0.8 | `public/index.php:19` | Redirects to `patients.php` | none |

## Steps 1–21: The request, from session check to HTML rendering

| # | file:line | What happens | PHP 8.3 / security / logic note |
|---|---|---|---|
| 1 | `public/patients.php:10` → `includes/auth.php:6-8` | `session_start()` when `$_SESSION` is not set | none |
| 2 | `includes/auth.php:10` → `config/db.php:8` → `config/config.php:7-19` | Error level and DB_* constants come from `getenv` | `config.php:7` hides `E_DEPRECATED`/`E_NOTICE`, which masks migration warnings. `config.php:8`: `display_errors=1` (an information leak) |
| 3 | `public/patients.php:11` → `classes/PatientManager.php:14-15` | Requires `db.php` and `helpers.php` | **PHP 8.3:** `helpers.php:56` declares an optional parameter before a required one, which is a compile-time deprecation |
| 4 | `public/patients.php:13` → `includes/auth.php:38-43` | `require_login()`: `user_id` and `tenant_id` are set, so the request continues | none |
| 5 | `public/patients.php:15` → `includes/auth.php:45-47` | `current_tenant_id()` returns `(int)1` | none |
| 6 | `public/patients.php:16` → `classes/PatientManager.php:18-23` | `new PatientManager(1)` | **PHP 8.3:** the PHP 4 constructor `function PatientManager()` (`:21`) is no longer a constructor, so `$this->tenant_id` stays `null`. `var` (`:18`) still works but is legacy |
| 7 | `public/patients.php:20` | The POST branch is skipped. `&&` short-circuits, so `$_POST['action']` is not read | **PHP 8.3** (POST only): a missing `action` key gives an "Undefined array key" warning |
| 8 | `public/patients.php:30-31` | `$keyword = 'Chua'`, `$status = 'pending'` | **PHP 8.3:** without `q`/`status` you get "Undefined array key" warnings, and a later null is passed to `htmlspecialchars` |
| 9 | `public/patients.php:33` → `classes/PatientManager.php:31-33` | Base SQL: `... FROM patients WHERE tenant_id = 1` | **PHP 8.3:** with step 6 unfixed, this becomes `WHERE tenant_id = ` (a SQL syntax error) |
| 10 | `classes/PatientManager.php:36` → `config/db.php:57-60` → `:12-35` | `db_escape('Chua')` → `db_connect()` → `mysql_connect` (`:23`) | **PHP 8.3: the first fatal on this path**, "Call to undefined function mysql_connect()" (matches `logs/php_errors.log:4`) |
| 11 | `classes/PatientManager.php:38` | Appends `AND first_name LIKE '%Chua%' OR last_name LIKE '%Chua%' OR mrn = 'Chua'` | **Security (MED-101):** the `OR` conditions have no parentheses, which leaks across tenants. Escaped-string SQL is used instead of prepared statements (coding-standards §2) |
| 12 | `classes/PatientManager.php:45-47` | `if ($status != '' && $status != 0)` | **PHP 8 behaviour change:** in 5.6, `'pending' != 0` is false, so the status filter is skipped. In 8.x it is true, so `AND status = 'pending'` is appended |
| 13 | `classes/PatientManager.php:49` | `ORDER BY last_name, first_name` | none |
| 14 | `classes/PatientManager.php:52` | `$this->last_query = $sql` | **PHP 8.2+:** creating a dynamic property is deprecated |
| 15 | `classes/PatientManager.php:54-55` → `config/db.php:37-55` | `mysql_query` / `mysql_fetch_assoc` | **PHP 8.3:** fatal. `db.php:41` would `error_log` the full SQL with the search term (a PII-to-disk risk) |
| 16 | `classes/PatientManager.php:59-63` | `reset()` + `while (list() = each())` builds `full_name` | **PHP 8.3:** `each()` was removed, so this is a fatal |
| 17 | `public/patients.php:36-44` | Inline count of active/pending rows | Business logic in the view (a Module 7 extraction target) |
| 18 | `public/patients.php:50,53` | `APP_NAME` and `$tenant_id` are echoed (the int is safe) | none |
| 19 | `public/patients.php:66-71` | The form re-renders with `htmlspecialchars($keyword)` | **PHP 8.1+:** passing null is deprecated (when `q` is absent) |
| 20 | `public/patients.php:76` | `count($patients)` | Safe, because `searchPatients` always returns an array |
| 21 | `public/patients.php:88-98` | Rows are rendered with `htmlspecialchars(...)`. `tenant_id` is shown per row, which makes the leak visible | **PHP 8.1+:** `dob`, `phone` and `insurance_provider` can be NULL in `schema_php8_tables.sql:46-52`, so passing them is deprecated. Displaying phone and DOB is PII exposure (acceptable in the UI, but must not be logged) |

---

## Confirmed Observations

- **C1.** On PHP 8.3 the request dies at step 10 (`config/db.php:23`), and login dies at step 0.4. This matches `logs/php_errors.log:4`.
- **C2.** The PHP 4 constructor, `each()`, `mysql_*` and the dynamic property are all on this path (steps 6, 10, 15, 16, 14).
- **C3.** MED-101: the SQL from steps 11–12 matches by surname regardless of `tenant_id`. `database/seed.sql:21,25` contain `MRN-1001` (tenant 1) and `MRN-2001` (tenant 2), both surnamed Chua and both `active`.
- **C4.** On PHP 5.6 (legacy DB), `status=pending` is ignored (step 12). The page shows **2 rows** (MRN-1001 and MRN-2001) with Pending: 0, which matches `logs/app.log:4`.
- **C5.** Once 8.3 is compatible but before MED-101 is fixed, the status filter is appended *after* the unparenthesised ORs. `AND` binds tighter than `OR`, so the WHERE becomes `(tenant=1 AND first LIKE) OR (last LIKE) OR (mrn='Chua' AND status='pending')`. It still returns **both** Chua rows, so the status filter has no effect.
- **C6.** After the MED-101 fix, the WHERE is `tenant=1 AND (...) AND status='pending'`, which returns **0 rows**, because MRN-1001 is `active`.
- **C7.** `database/seed_php8_tables.sql:10` stores `admin_sunrise` with a **bcrypt** hash, but `includes/auth.php:15` compares against `md5()`. **Login against `medcare_php8_XX` always fails** until `password_verify()` is used. This blocks the whole trace on the target DB.
- **C8.** Security: default credentials in the HTML (0.2), MD5 (0.4), no session regeneration (0.6), escaped-string SQL instead of placeholders (11), `display_errors=1` (2).

## Hypotheses (not verifiable without running the app or the live DB)

- **H1.** The trainee's cloud DB (`medcare_php8_15` / `medcare_legacy_15`) contains the same seed rows as the repo's seed files.
- **H2.** The PHP 5.6 + MariaDB 12 handshake works for `mysql_connect`. This depends on the `collation_server` setting in `database/dbs.md:16`.
- **H3.** The MariaDB server `sql_mode` is strict, so `'0000-00-00'` in `createPatient` (`classes/PatientManager.php:82`) is rejected on the php8 DB. This is the POST path, not this GET.
- **H4.** Users rely on the 5.6 behaviour where `status=pending` is ignored. If so, fixing it is a visible behaviour change that needs product sign-off.

---

## How to Verify This Trace

**1. Code check (every step).** In VS Code press `Ctrl+P`, type the file name, then `Ctrl+G` and the line number. Confirm the code matches the "What happens" column.

**2. Runtime check (from `training/`: `docker compose up -d --build`).**

| Check | What to do | Expected result |
|---|---|---|
| C3 + C4 | http://localhost:8056 → **Sign In** → http://localhost:8056/patients.php?q=Chua&status=pending | 2 rows: MRN-1001 (Tenant 1) and MRN-2001 (Tenant 2), "Pending: 0" |
| C1 | http://localhost:8083 → **Sign In** | Login page loads; submitting fails with `Call to undefined function mysql_connect()` in `config/db.php:23` |

**3. Database check (MySQL client on `medcare_php8_XX`, credentials from `.env`).**

```sql
-- C5: buggy WHERE as PHP 8 builds it -> expect 2 rows (both tenants)
SELECT mrn, tenant_id, status FROM patients
WHERE tenant_id = 1 AND first_name LIKE '%Chua%' OR last_name LIKE '%Chua%' OR mrn = 'Chua' AND status = 'pending';

-- C6: with parentheses (MED-101 fix) -> expect 0 rows
SELECT mrn, tenant_id, status FROM patients
WHERE tenant_id = 1 AND (first_name LIKE '%Chua%' OR last_name LIKE '%Chua%' OR mrn = 'Chua') AND status = 'pending';

-- C7: hash format -> php8 DB '$2y$' (bcrypt), legacy DB 32 hex chars (MD5)
SELECT username, LEFT(password_hash, 4) FROM users WHERE username = 'admin_sunrise';
```

**4. Audit tool.** Open http://localhost:8056/pii_audit.php, tick `includes/auth.php`, `includes/helpers.php`, `classes/PatientManager.php`, `classes/BillingManager.php`, `public/patients.php` and `logs/app.log`, then click **Scan & Save report**. The checklist must show `[YES]` for:
1. Authentication traced (`require_login()`, `current_tenant_id()`)
2. SQL in `PatientManager::searchPatients()` inspected
3. PHP 8.3 syntax/comparison issues and data-isolation issues

The full result is saved to `training/reports/<name>_<YYYYMMDD_HHMMSS>.txt`.
