<?php

declare(strict_types=1);

/**
 * MedCare CRM - Patients Directory (PHP 8.3, PDO)
 * Used in:
 *  - Module 2: Request tracing from entry point -> business logic -> DB
 *  - Module 3 & 4: Ticket MED-101 (cross-tenant leak + status=='0' comparison bug)
 *  - Module 7: Extract business logic from a large PHP page into a testable service
 *
 * PHP 5.6 -> 8.3 compatibility pass (behaviour-preserving; the Module 7 extraction is a separate change):
 *  1. declare(strict_types=1) + __DIR__ instead of dirname(__FILE__).
 *  2. Undefined $_SERVER / $_POST / $_GET keys -> ?? defaults (PHP 8 "Undefined array key" warnings).
 *  3. Request values -> is_string() guards: q[]=x or status[]=x would otherwise be a TypeError in
 *     PatientManager::searchPatients(?string, ?string) and htmlspecialchars() under strict_types.
 *  4. Nullable columns (dob, phone, insurance_provider are NULL-able in medcare_php8_XX) ->
 *     (string) (... ?? ''). htmlspecialchars(null) is deprecated in 8.1 and a TypeError under strict_types.
 *  5. Loose ==/!= on strings -> ===/!== (the PHP 8 string<->number comparison change behind MED-101).
 *  6. APP_NAME is escaped like every other value written into the HTML.
 *
 * CLAUDE.md rule 1: all patient data comes from PatientManager, which is bound to the session's
 * tenant_id. Nothing on this page queries the database directly.
 */

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../classes/PatientManager.php';

require_login();

$tenant_id = current_tenant_id();
$manager   = new PatientManager($tenant_id);
$message   = '';

// Handle inline patient creation (mixed controller + validation + view - Module 7 extracts this)
$request_method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$post_action    = $_POST['action'] ?? '';

if ($request_method === 'POST' && $post_action === 'create_patient') {
    $res = $manager->createPatient($_POST);
    if (isset($res['error'])) {
        $message = 'Error: ' . $res['error'];
    } else {
        $message = 'Patient created with ID #' . $res['id'];
    }
}

// Missing or array-valued parameters fall back to '' ("no keyword" / "all statuses").
$keyword = is_string($_GET['q'] ?? null) ? $_GET['q'] : '';
$status  = is_string($_GET['status'] ?? null) ? $_GET['status'] : '';

$patients = $manager->searchPatients($keyword, $status);

// Inline stats calculation (should be extracted to a service in Module 7)
$active_count  = 0;
$pending_count = 0;
foreach ($patients as $p) {
    if ($p['status'] === 'active') {
        $active_count++;
    } elseif ($p['status'] === 'pending') {
        $pending_count++;
    }
}
?>
<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>Patients - <?= htmlspecialchars(APP_NAME) ?></title>
</head>
<body>
    <h1>Patients Directory (Clinic Tenant #<?= $tenant_id ?>)</h1>
    <p>
        <a href="index.php">Home</a> |
        <a href="appointments.php">Appointments</a> |
        <a href="billing.php">Billing</a> |
        <a href="reports.php">Reports</a>
    </p>

    <?php if ($message !== ''): ?>
        <p><strong><?= htmlspecialchars($message) ?></strong></p>
    <?php endif; ?>

    <form method="get" action="patients.php">
        <input type="text" name="q" value="<?= htmlspecialchars($keyword) ?>" placeholder="Search name or MRN">
        <select name="status">
            <option value="">All Statuses</option>
            <option value="active" <?= $status === 'active' ? 'selected' : '' ?>>Active</option>
            <option value="pending" <?= $status === 'pending' ? 'selected' : '' ?>>Pending</option>
            <option value="inactive" <?= $status === 'inactive' ? 'selected' : '' ?>>Inactive</option>
        </select>
        <button type="submit">Search</button>
    </form>

    <p>Showing <?= count($patients) ?> patients (Active: <?= $active_count ?>, Pending: <?= $pending_count ?>)</p>

    <table border="1" cellpadding="6">
        <tr>
            <th>MRN</th>
            <th>Tenant</th>
            <th>Full Name</th>
            <th>DOB</th>
            <th>Phone</th>
            <th>Insurance</th>
            <th>Status</th>
        </tr>
        <?php foreach ($patients as $p): ?>
        <tr>
            <td><?= htmlspecialchars((string) $p['mrn']) ?></td>
            <td><?= (int) $p['tenant_id'] ?></td>
            <td><?= htmlspecialchars((string) $p['full_name']) ?></td>
            <td><?= htmlspecialchars((string) ($p['dob'] ?? '')) ?></td>
            <td><?= htmlspecialchars((string) ($p['phone'] ?? '')) ?></td>
            <td><?= htmlspecialchars((string) ($p['insurance_provider'] ?? '')) ?></td>
            <td><?= htmlspecialchars((string) $p['status']) ?></td>
        </tr>
        <?php endforeach; ?>
    </table>
</body>
</html>
