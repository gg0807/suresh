# MED-101 — Fix Output

**Ticket**: MED-101 — Patient search shows other clinics' patients and ignores the "Pending" status filter
**File changed**: `classes/PatientManager.php` (only `searchPatients()`)
**Files reviewed, not changed**: `public/patients.php`, `config/db.php`, `logs/app.log`, `docs/architecture.md`
**Code executed**: No. Verification steps are listed below for you to run.

---

## 1. How the request flows

```
public/patients.php
  $tenant_id = current_tenant_id();              // from $_SESSION, e.g. 1
  $keyword   = $_GET['q'];                       // "Chua"
  $status    = $_GET['status'];                  // "pending"
  $manager->searchPatients($keyword, $status)
        │
        ▼
classes/PatientManager.php :: searchPatients()   // builds the SQL string  ← both bugs are here
        │
        ▼
config/db.php :: db_query() / db_fetch_all()     // runs the SQL as given (no bug here)
```

`logs/app.log` line 4 confirms the first bug in production:
`Search query returned 2 rows for tenant_id=1 keyword="Chua" (expected 1; tenant_id=2 row leaked)`

---

## 2. Bug 1 — Search shows other clinics' patients

### Root cause
In SQL, `AND` is evaluated before `OR`. The keyword conditions were added without parentheses:

```sql
WHERE tenant_id = 1 AND first_name LIKE '%Chua%' OR last_name LIKE '%Chua%' OR mrn = 'Chua'
```

MySQL reads this as:

```sql
WHERE (tenant_id = 1 AND first_name LIKE '%Chua%')
   OR last_name LIKE '%Chua%'          -- no tenant check
   OR mrn = 'Chua'                     -- no tenant check
```

So any patient whose last name or MRN matches is returned, **whichever clinic they belong to**. That is how `MRN-2001` Liam Chua (`tenant_id = 2`) appeared.

### Fix
```diff
-            // INTENTIONAL BUG: Missing parentheses around OR conditions -> cross-tenant leak!
-            $sql .= " AND first_name LIKE '%" . $safe . "%' OR last_name LIKE '%" . $safe . "%' OR mrn = '" . $safe . "'";
+            // MED-101 FIX: OR conditions grouped in parentheses so tenant_id scoping applies to every match.
+            $sql .= " AND (first_name LIKE '%" . $safe . "%' OR last_name LIKE '%" . $safe . "%' OR mrn = '" . $safe . "')";
```

The SQL is now:

```sql
WHERE tenant_id = 1 AND (first_name LIKE '%Chua%' OR last_name LIKE '%Chua%' OR mrn = 'Chua')
```

Every match is now limited to the logged-in clinic's `tenant_id`.

---

## 3. Bug 2 — "Pending" status filter is ignored

### Root cause
```php
if ($status != '' && $status != 0) {
```
`$status != 0` compares a string with an integer. How PHP handles that depends on the version:

| Expression        | PHP 5.6 / 7.x                       | PHP 8.0+                          |
|-------------------|-------------------------------------|-----------------------------------|
| `'pending' == 0`  | `true` (`'pending'` is cast to `0`) | `false` (0 is compared as `'0'`)  |
| `'pending' != 0`  | **`false`** → filter skipped        | `true` → filter applied           |
| `'0' != 0`        | `false` → filter skipped            | `false` → filter skipped          |
| `'' != ''`        | `false` → filter skipped            | `false` → filter skipped          |

On PHP 5.6 this meant every non-numeric status (`pending`, `active`, `inactive`) failed the check, so no `status` filter was added and all patients came back. The same code behaved differently on PHP 8.x, which breaks the requirement that behaviour be the same on both versions.

### Fix
```diff
-        if ($status != '' && $status != 0) {
+        // MED-101 FIX: strict string comparison so 'pending' is never treated as 0 (same on PHP 5.6 and 8.x).
+        // '' and '0' (legacy bookmarks) still mean "all statuses".
+        if ((string)$status !== '' && (string)$status !== '0') {
```

- `(string)` turns `null` (when `$_GET['status']` is missing), the integer `0` and the string `'0'` into `''` / `'0'`, so the "all statuses" cases still work.
- `!==` compares strings strictly, with no type juggling, so the result is the same on PHP 5.6 and PHP 8.3.

| `$status` input           | Status filter added?   | Result                       |
|---------------------------|------------------------|------------------------------|
| `'pending'`               | Yes, `status = 'pending'` | Only pending patients     |
| `'active'` / `'inactive'` | Yes                    | Only that status             |
| `''`                      | No                     | All statuses (legacy)        |
| `'0'`                     | No                     | All statuses (legacy bookmark) |
| `null` (no `status` param)| No                     | All statuses                 |
| `0` (int)                 | No                     | All statuses                 |

The value is still passed through `db_escape()` exactly as before.

---

## 4. Out of scope (left as found)

As you asked, I only fixed the two MED-101 bugs and added no new logic. These problems are already flagged in the file header and are left for their own modules:

- PHP 4-style constructor `function PatientManager()` — not called on PHP 8.0+, so `tenant_id` would never be set. **This must be fixed before running on PHP 8.3.**
- `each()` loop — removed in PHP 8.0 (fatal error).
- `mysql_*` extension in `config/db.php` — removed in PHP 7.0.
- Dynamic property `$this->last_query` — deprecated in PHP 8.2.
- Undefined index warnings for `$_GET['q']` / `$_GET['status']` in `public/patients.php`.
- `createPatient()` writes the full payload, including `national_id`, to the log (PII). You can see this in `logs/app.log` line 3. Compliance issue, separate ticket.
- The acceptance criterion about automated regression tests is **not done yet**. The project has no tests, and adding a test harness was outside the "just fix the bug" scope. Suggested cases are in section 5.

> Because of the first three items, the codebase in its current form only runs on PHP 5.6. The fix itself uses only syntax that works on both PHP 5.6 and 8.3.

---

## 5. How to verify (for you to run)

Log in as `admin_sunrise` (`tenant_id = 1`) on the PHP 5.6 environment.

| # | Request                                   | Expected result                              |
|---|-------------------------------------------|----------------------------------------------|
| 1 | `patients.php?q=Chua`                     | 1 row: `MRN-1001` Daniel Chua                |
| 2 | `patients.php?q=MRN-2001`                 | 0 rows (MRN belongs to tenant 2)             |
| 3 | `patients.php?status=pending`             | 1 row: `MRN-1003` Raymond Koh                |
| 4 | `patients.php?status=`                    | All tenant 1 patients, every status          |
| 5 | `patients.php?status=0`                   | All tenant 1 patients, every status          |
| 6 | `patients.php` (no params)                | All tenant 1 patients, every status          |
| 7 | `patients.php?q=Chua&status=pending`      | 0 rows (Daniel Chua is not pending)          |
| 8 | Every result row                          | "Tenant" column is always `1`                |

You can also check the SQL that was built through `$manager->last_query`. It should look like this:

```sql
SELECT ... FROM patients WHERE tenant_id = 1 AND (first_name LIKE '%Chua%' OR last_name LIKE '%Chua%' OR mrn = 'Chua') AND status = 'pending' ORDER BY last_name ASC, first_name ASC
```
