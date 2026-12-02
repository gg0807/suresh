<?php

declare(strict_types=1);

/**
 * MedCare CRM - Clinic Revenue & Doctor Utilization Report (PHP 8.3, PDO)
 * Used in:
 *  - Module 5: Compatibility checklist exercise
 *  - Module 6: AI-assisted migration workshop
 *  - Module 9: Maintenance ticket MED-104
 *  - Module 11: Capstone (MED-105)
 *
 * PHP 5.x -> 8.3 blockers resolved here:
 *  1. mysql_* via db.php      -> PDO db_query() with bound parameters (no db_escape(), no
 *                                interpolated $tenant_id). Placeholders are all distinct because
 *                                native prepares (EMULATE_PREPARES=false) reject repeated names.
 *  2. each() loop             -> foreach.
 *  3. create_function()       -> typed closure using <=>.
 *  4. 'continue' in switch    -> 'continue 2'. Same result as before: in every PHP version a bare
 *                                continue inside switch acted like break, and the 'void' case had
 *                                nothing after it, so void invoices were already excluded.
 *  5. implode($arr, $glue)    -> implode($glue, $arr).
 *  6. count($null_var)        -> $doctor_list is always an array (array_values()).
 *  7. Undefined $_GET keys    -> ?? '' and is_string() (from[]=x would otherwise be a TypeError in
 *                                htmlspecialchars()/urlencode() under strict_types).
 *
 * CLAUDE.md rule 1: the joined patients / appointments / users rows are now also pinned to the
 * invoice's tenant (in the ON clause, so the LEFT JOINs stay LEFT JOINs).
 */

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/helpers.php';

require_login();
$tenant_id = current_tenant_id();

$from = is_string($_GET['from'] ?? null) ? $_GET['from'] : '';
$to   = is_string($_GET['to'] ?? null) ? $_GET['to'] : '';

$where  = 'i.tenant_id = :tenant_id';
$params = ['tenant_id' => $tenant_id];
if ($from !== '' && $to !== '') {
    $where .= ' AND i.issued_date BETWEEN :from_date AND :to_date';
    $params['from_date'] = $from;
    $params['to_date']   = $to;
}

$sql = 'SELECT i.invoice_no, i.status, i.total_due, i.amount_paid, i.issued_date, '
     . 'p.mrn, p.first_name, p.last_name, u.full_name AS doctor_name '
     . 'FROM invoices i '
     . 'JOIN patients p ON p.id = i.patient_id AND p.tenant_id = i.tenant_id '
     . 'LEFT JOIN appointments a ON a.id = i.appointment_id AND a.tenant_id = i.tenant_id '
     . 'LEFT JOIN users u ON u.id = a.doctor_id AND u.tenant_id = i.tenant_id '
     . 'WHERE ' . $where . ' '
     . 'ORDER BY i.issued_date DESC';

$rows = db_fetch_all(db_query($sql, $params));

$summary_by_doctor = [];
$grand_total       = 0.0;
$collected_total   = 0.0;

foreach ($rows as $row) {
    switch ($row['status']) {
        case 'void':
            continue 2; // skip voided invoices (next row)
        case 'paid':
        case 'partial':
        case 'unpaid':
            $doc = !empty($row['doctor_name']) ? (string) $row['doctor_name'] : 'Unassigned';
            if (!isset($summary_by_doctor[$doc])) {
                $summary_by_doctor[$doc] = ['doctor' => $doc, 'billed' => 0.0, 'collected' => 0.0, 'invoices' => []];
            }
            $summary_by_doctor[$doc]['billed']     += (float) $row['total_due'];
            $summary_by_doctor[$doc]['collected']  += (float) $row['amount_paid'];
            $summary_by_doctor[$doc]['invoices'][]  = (string) $row['invoice_no'];
            $grand_total     += (float) $row['total_due'];
            $collected_total += (float) $row['amount_paid'];
            break;
    }
}

// Highest billed first.
$doctor_list = array_values($summary_by_doctor);
if (count($doctor_list) > 1) {
    usort($doctor_list, static fn (array $a, array $b): int => $b['billed'] <=> $a['billed']);
}

// Optional CSV export
if (($_GET['export'] ?? '') === 'csv') {
    header('Content-Type: text/csv');
    header('Content-Disposition: attachment; filename="clinic_report.csv"');
    echo "Doctor,Billed,Collected,Invoices\n";
    foreach ($doctor_list as $item) {
        $inv_list = implode('; ', $item['invoices']);
        echo sprintf("\"%s\",%.2f,%.2f,\"%s\"\n", $item['doctor'], $item['billed'], $item['collected'], $inv_list);
    }
    exit;
}
?>
<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>Clinic Reports - <?php echo APP_NAME; ?></title>
</head>
<body>
    <h1>Clinic Revenue Report (Tenant #<?php echo $tenant_id; ?>)</h1>
    <p><a href="index.php">Home</a> | <a href="patients.php">Patients</a> | <a href="appointments.php">Appointments</a> | <a href="billing.php">Billing</a></p>

    <form method="get" action="reports.php">
        From: <input type="date" name="from" value="<?php echo htmlspecialchars($from); ?>">
        To: <input type="date" name="to" value="<?php echo htmlspecialchars($to); ?>">
        <button type="submit">Filter</button>
        <a href="reports.php?from=<?php echo urlencode($from); ?>&amp;to=<?php echo urlencode($to); ?>&amp;export=csv">Export CSV</a>
    </form>

    <p>Total Billed: <strong>$<?php echo number_format($grand_total, 2); ?></strong> |
       Total Collected: <strong>$<?php echo number_format($collected_total, 2); ?></strong> |
       Outstanding: <strong>$<?php echo number_format($grand_total - $collected_total, 2); ?></strong></p>

    <table border="1" cellpadding="6">
        <tr>
            <th>Doctor</th>
            <th>Invoices</th>
            <th>Total Billed</th>
            <th>Total Collected</th>
        </tr>
        <?php foreach ($doctor_list as $doc): ?>
        <tr>
            <td><?php echo htmlspecialchars($doc['doctor']); ?></td>
            <td><?php echo htmlspecialchars(format_tags_legacy($doc['invoices'])); ?></td>
            <td>$<?php echo number_format($doc['billed'], 2); ?></td>
            <td>$<?php echo number_format($doc['collected'], 2); ?></td>
        </tr>
        <?php endforeach; ?>
    </table>
</body>
</html>
