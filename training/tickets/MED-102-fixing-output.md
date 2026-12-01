# MED-102 — Change Request Plan

**Ticket**: MED-102 — Follow-up appointment summary and cross-tenant validation
**Type**: Change Request (Medium Priority)
**Status of this document**: Plan only. **No code has been changed or run.** The code blocks below are proposed changes for review.
**Files in scope**: `public/appointments.php` (the only file that changes)
**Files reviewed for context**: `includes/auth.php`, `config/db.php`, `includes/helpers.php`, `database/schema.sql`, `database/seed.sql`, `docs/architecture.md`, `docs/coding-standards.md`

---

## 1. Summary of the change

| # | Requirement | Type |
|---|-------------|------|
| R1 | Summary bar: total **scheduled** appointments for the current clinic | New feature |
| R2 | Summary bar: total projected consultation fees for **scheduled** appointments | New feature |
| R3 | Quick filter for `visit_type = 'follow_up'` | New feature |
| R4 | `POST action=schedule` must reject a `patient_id` / `doctor_id` that does not belong to the logged-in `tenant_id` | Security fix (found in QA audit) |

---

## 2. Current state (what the code does today)

How a request moves through `public/appointments.php`:

```
GET/POST public/appointments.php
  require_login();  $tenant_id = current_tenant_id();      // from $_SESSION
  │
  ├─ POST action=schedule (lines 15–33)
  │     (int) patient_id, (int) doctor_id, db_escape(visit_type) ...
  │     INSERT INTO appointments (... tenant_id = $tenant_id ...)   ← no ownership check (R4)
  │
  ├─ List query (lines 35–47)
  │     SELECT a.*, p.*, u.full_name FROM appointments a JOIN patients p JOIN users u
  │     WHERE a.tenant_id = $tenant_id [AND a.status = ?]           ← status filter only, no visit_type (R3)
  │
  └─ HTML table (lines 49–86)                                       ← no summary bar (R1, R2)
```

### Gaps found

| # | Finding | Where | Risk |
|---|---------|-------|------|
| G1 | `patient_id` and `doctor_id` are only cast to `int`. Nothing checks that they belong to `$tenant_id`. A Sunrise user can book Harborview's patient `id=5` with Harborview's doctor `id=5`. The row is saved with `tenant_id = 1` and linked to tenant 2's data. | lines 16–26 | **High** (breaks multi-tenant isolation, `docs/architecture.md` §1) |
| G2 | The list query `JOIN`s `patients` and `users` on `id` only, not on `tenant_id`. Any cross-tenant row created through G1 would then show tenant 2's patient name and MRN to tenant 1. | lines 36–40 | **High** (PII leak, follows from G1) |
| G3 | `visit_type` is escaped but not checked against the allowed values. `db.php` sets `sql_mode = 'NO_ENGINE_SUBSTITUTION'`, which is not strict, so MySQL silently stores an invalid ENUM value as `''`. | line 19 | Medium (bad data) |
| G4 | `doctor_id` is not checked to be a user with `role = 'doctor'` who is active. A receptionist's user ID is accepted. | line 17 | Medium |
| G5 | There is no summary bar and no `visit_type` filter. | — | Feature gap (R1–R3) |

`appointment_date` and the fee input are not validated either. That is outside the scope of this ticket (see §8).

---

## 3. Open questions: recommended answers (need sign-off)

The ticket leaves these open. Below is the answer this plan assumes. **Please confirm before implementation.**

| # | Question | Recommended answer | Reason |
|---|----------|--------------------|--------|
| Q1 | Should `cancelled` / `no_show` appointments be left out of the projected fee summary? | **Yes.** Count and sum only `status = 'scheduled'`. `completed`, `cancelled` and `no_show` are all excluded. | The requirement says "for scheduled appointments". Completed visits are already billed through `invoices`, so including them would count that revenue twice. Cancelled and no-show visits will not be billed. |
| Q2 | Should doctors see only their own appointments, or all clinic appointments? | **Keep current behaviour: all clinic appointments**, for every role. | The ticket does not ask for role-based visibility. Changing it here would be scope creep and could break receptionist workflows. Raise a separate ticket if Operations wants it. |
| Q3 | PDO directly, or stay compatible with `db.php` until migration? | **Stay with `db.php`** (`db_query`, `db_escape`, `(int)` casts) for this change. | Production runs PHP 5.6 on the `mysql_*` wrapper. A second PDO connection on one page would mix two database layers and two error-handling styles. The PDO move belongs to the migration work, which is covered by `docs/coding-standards.md` §2. All new SQL is kept simple so it can later be turned into prepared statements one-for-one. |
| Q4 *(new)* | Should the summary bar follow the active filters (`status`, `visit_type`)? | **No.** The summary always shows clinic-wide totals for `scheduled` appointments. | The requirement says "for the current clinic". If the numbers changed with the filters, receptionists would read them wrongly. |
| Q5 *(new)* | Should the summary cover all dates, or only upcoming appointments? | **All scheduled appointments, any date.** | This matches the wording of the requirement. If the business wants "upcoming only", add `AND appointment_date >= NOW()` to the summary query. |

---

## 4. Proposed design

All changes are in `public/appointments.php`. There are no schema changes, no new files and no new dependencies.

### 4.1 R4: cross-tenant validation on `POST action=schedule` (fixes G1, G3, G4)

Before the `INSERT`, run two scoped lookups and an allowed-values check. If any of them fails, stop and show an error; nothing is inserted.

```php
// Proposed: replaces lines 15–33
$allowed_visit_types = array('consultation', 'follow_up', 'lab_review', 'vaccination');

if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['action']) && $_POST['action'] == 'schedule') {
    $patient_id     = (int)$_POST['patient_id'];
    $doctor_id      = (int)$_POST['doctor_id'];
    $visit_type_raw = isset($_POST['visit_type']) ? (string)$_POST['visit_type'] : '';
    $appt_date      = db_escape($_POST['appointment_date']);
    $complaint      = db_escape(sanitize_input($_POST['chief_complaint']));
    $fee            = (float)$_POST['consultation_fee'];

    // MED-102: patient must belong to the logged-in clinic
    $patient_ok = db_fetch_all(db_query(
        "SELECT id FROM patients WHERE id = $patient_id AND tenant_id = $tenant_id LIMIT 1"
    ));

    // MED-102: doctor must belong to the logged-in clinic, be an active user, and have the doctor role
    $doctor_ok = db_fetch_all(db_query(
        "SELECT id FROM users WHERE id = $doctor_id AND tenant_id = $tenant_id "
        . "AND role = 'doctor' AND is_active = 1 LIMIT 1"
    ));

    if (count($patient_ok) !== 1 || count($doctor_ok) !== 1) {
        $notice = 'Could not schedule appointment: invalid patient or doctor.';
    } elseif (!in_array($visit_type_raw, $allowed_visit_types, true)) {
        $notice = 'Could not schedule appointment: invalid visit type.';
    } else {
        $visit_type = db_escape($visit_type_raw);
        $sql = "INSERT INTO appointments ... (unchanged) ...";
        $notice = db_query($sql) ? 'Appointment scheduled.' : 'Could not schedule appointment.';
    }
}
```

Design notes:
- **One generic error message** for "patient or doctor not found". It does not say whether the ID exists in another clinic, so it cannot be used to probe other tenants' IDs.
- `in_array(..., true)` uses strict comparison. It behaves the same on PHP 5.6 and 8.3, which is the lesson from MED-101.
- `isset($_POST['action'])` avoids the undefined-index warning on PHP 8.
- Rejected attempts are **not** logged with request data, so no PII goes into `logs/app.log` (`docs/architecture.md` §2).

### 4.2 Defence in depth on the list query (fixes G2)

Add tenant scoping to both `JOIN`s. Then even a bad row that already exists (for example, one created before this fix) cannot show another clinic's patient or doctor.

```diff
 $sql = "SELECT a.*, p.mrn, p.first_name, p.last_name, u.full_name AS doctor_name "
      . "FROM appointments a "
-     . "JOIN patients p ON p.id = a.patient_id "
-     . "JOIN users u ON u.id = a.doctor_id "
+     . "JOIN patients p ON p.id = a.patient_id AND p.tenant_id = a.tenant_id "
+     . "JOIN users u ON u.id = a.doctor_id AND u.tenant_id = a.tenant_id "
      . "WHERE a.tenant_id = $tenant_id";
```

### 4.3 R3: `visit_type` quick filter

- Read `$_GET['visit_type']` and accept it **only** if it is in `$allowed_visit_types` (strict `in_array`). Any other value is treated as "no filter".
- Add `AND a.visit_type = '...'` to the list query when the value is valid.
- It combines with the existing `status` filter, so `?status=scheduled&visit_type=follow_up` works.

```php
$filter_visit_type = (isset($_GET['visit_type']) && in_array($_GET['visit_type'], $allowed_visit_types, true))
    ? $_GET['visit_type'] : '';
...
if ($filter_visit_type !== '') {
    $sql .= " AND a.visit_type = '" . db_escape($filter_visit_type) . "'";
}
```

UI: add links above the table: **All** (`appointments.php`) | **Follow-ups only** (`appointments.php?visit_type=follow_up`). Show the active filter in bold.

### 4.4 R1 + R2: summary bar

A separate aggregate query, always scoped to the tenant and always `status = 'scheduled'`. Per Q4, it ignores the filters.

```php
$summary_rows = db_fetch_all(db_query(
    "SELECT COUNT(*) AS scheduled_count, COALESCE(SUM(consultation_fee), 0) AS projected_fees "
    . "FROM appointments "
    . "WHERE tenant_id = $tenant_id AND status = 'scheduled'"
));
$scheduled_count = isset($summary_rows[0]) ? (int)$summary_rows[0]['scheduled_count'] : 0;
$projected_fees  = isset($summary_rows[0]) ? (float)$summary_rows[0]['projected_fees'] : 0.0;
```

```html
<p><strong>Scheduled appointments:</strong> <?php echo $scheduled_count; ?>
 | <strong>Projected consultation fees:</strong> $<?php echo number_format($projected_fees, 2); ?></p>
```

- The sum is calculated in SQL on the `DECIMAL(10,2)` column, not in a PHP float loop, so it avoids rounding drift.
- `COALESCE` returns `0` instead of `NULL` when the clinic has no scheduled appointments.
- The query is served by the existing index `idx_appt_tenant_date (tenant_id, ...)`. No new index is needed.

---

## 5. Implementation steps (in order, each a small reviewable commit)

Each step can be reviewed and released on its own. The security fix goes first.

1. **R4 + G2: security.** Add the patient/doctor ownership checks, the `visit_type` allowed-values check, and the tenant-scoped `JOIN`s. *(Highest priority. Can ship without the feature work.)*
2. **R3: filter.** Add the `visit_type` filter to the list query and the quick-filter links.
3. **R1 + R2: summary.** Add the summary query and the summary bar.
4. **Docs.** Update the header comment in `appointments.php` and record the confirmed answers to Q1–Q5 on the ticket.

Estimated size: about 40–50 changed lines in one file.

---

## 6. Test plan (for you to run, PHP 5.6 + seed data)

Expected values come from `database/seed.sql`.

### 6.1 Summary bar (R1, R2)

| # | Logged in as | Expected |
|---|--------------|----------|
| T1 | `admin_sunrise` (tenant 1) | Scheduled = **2** (appt #3, #4), Projected fees = **$155.00** (95.00 + 60.00) |
| T2 | `admin_harbor` (tenant 2) | Scheduled = **1** (appt #6), Projected fees = **$45.00** |
| T3 | tenant 1, `?visit_type=follow_up` | Summary is still **2 / $155.00** (filters do not change it, Q4) |
| T4 | tenant 1, after marking appt #3 `cancelled` in the DB | Scheduled = **1**, Fees = **$60.00** (Q1) |

### 6.2 Follow-up filter (R3)

| # | Request (tenant 1) | Expected rows |
|---|--------------------|---------------|
| T5 | `appointments.php?visit_type=follow_up` | 2 rows: appt #2 (completed), #4 (scheduled) |
| T6 | `appointments.php?visit_type=follow_up&status=scheduled` | 1 row: appt #4 |
| T7 | `appointments.php?visit_type=bogus` | Filter ignored: all 4 tenant-1 rows |
| T8 | `appointments.php?visit_type=follow_up` as tenant 2 | 0 rows (tenant 2 has no follow-ups) |

### 6.3 Cross-tenant validation (R4)

POST `action=schedule` while logged in as `admin_sunrise` (tenant 1):

| # | `patient_id` | `doctor_id` | `visit_type` | Expected |
|---|--------------|-------------|--------------|----------|
| T9  | 1 (tenant 1) | 2 (tenant 1 doctor) | `follow_up` | **Scheduled.** New row has `tenant_id = 1` |
| T10 | **5** (tenant 2) | 2 | `follow_up` | **Rejected:** "invalid patient or doctor". No row inserted |
| T11 | 1 | **5** (tenant 2 doctor) | `follow_up` | **Rejected.** No row inserted |
| T12 | 1 | **3** (tenant 1 *receptionist*) | `follow_up` | **Rejected** (role check) |
| T13 | 999 (does not exist) | 2 | `follow_up` | **Rejected**, same message as T10 |
| T14 | 1 | 2 | `checkup` (not in ENUM) | **Rejected:** "invalid visit type" |

After T10–T14, check with:
`SELECT COUNT(*) FROM appointments;` The count goes up only after T9.

### 6.4 Regression

| # | Check | Expected |
|---|-------|----------|
| T15 | `appointments.php` (no params), tenant 1 | Same 4 rows as before the change |
| T16 | `appointments.php?status=completed`, tenant 1 | 2 rows (#1, #2), as before |
| T17 | Every row shown to tenant 1 | Patient MRNs are all `MRN-1xxx` |

### 6.5 Automated tests

`docs/coding-standards.md` §6 asks for PHPUnit tests. The project has no test harness yet, and this logic is inline page code using `mysql_*`, so it cannot be unit-tested as it stands. The recommended follow-up is to move the validation and summary into an `AppointmentService` with a tenant-scoped repository (the Module 7 pattern), then cover T1–T14 with PHPUnit. **Not included in this change.**

---

## 7. Risks and rollback

| Risk | Mitigation |
|------|------------|
| Existing cross-tenant appointment rows (if G1 was ever exploited) disappear from the list once the `JOIN`s are tenant-scoped | Before release, run an audit query to find them: `SELECT a.id FROM appointments a JOIN patients p ON p.id = a.patient_id WHERE p.tenant_id <> a.tenant_id;` Do the same for `users`. Report any results to the Clinic Manager; do not delete them silently. |
| Receptionists used to booking with a non-doctor user ID | Seed data shows only `role = 'doctor'` users are valid providers. Confirm with Operations. |
| Rollback | A single-file change. Revert `public/appointments.php`. No schema or data migration to undo. |

---

## 8. Out of scope (noted, not planned here)

- Moving this page to PDO / prepared statements (Q3, migration work).
- Role-based appointment visibility for doctors (Q2).
- Validating the `appointment_date` format and the `consultation_fee` range.
- CSRF protection on the schedule POST (no token exists anywhere in the app yet).
- The page has no schedule form (POST is only reachable by a direct request). Adding a form UI was not requested.
- Legacy PHP 8 blockers in shared code (`mysql_*`, `each()`, PHP 4 constructors), which are tracked under the migration modules.
