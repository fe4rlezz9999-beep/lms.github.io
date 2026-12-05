<?php
require_once __DIR__ . '/../includes/auth_check.php';
require_role(['BD']);
require_once __DIR__ . '/../config/db.php';

// Fetch all collection history (CO + Cashier verification)
$stmtAllCol = $pdo->query("
    SELECT
        col.id,
        col.collection_date,
        u.full_name AS co_name,
        c.full_name AS customer_name,
        c.national_id,
        col.amount_collected,
        col.status,
        cs.full_name AS cashier_name,
        col.verified_at
    FROM collections col
    JOIN users u ON col.co_id = u.id
    JOIN loans l ON col.loan_id = l.id
    JOIN customers c ON l.customer_id = c.id
    LEFT JOIN users cs ON col.verified_by = cs.id
    ORDER BY col.collection_date DESC, col.id DESC
");
$allCollections = $stmtAllCol->fetchAll();

// Fetch all late / overdue loans
$stmtLate = $pdo->query("
    SELECT
        c.full_name AS customer_name,
        c.national_id,
        c.address,
        c.phone,
        u.full_name AS co_name,
        l.loan_amount,
        l.remaining_balance,
        l.next_due_date,
        DATEDIFF(CURDATE(), l.next_due_date) AS days_overdue
    FROM loans l
    JOIN customers c ON l.customer_id = c.id
    JOIN users u ON l.co_id = u.id
    WHERE l.status != 'completed'
      AND l.remaining_balance > 0
      AND (l.status = 'late' OR l.next_due_date < CURDATE())
    ORDER BY l.next_due_date ASC
");
$lateList = $stmtLate->fetchAll();

require_once __DIR__ . '/../includes/header.php';
?>

<h3 class="mb-4">Detailed CO, Cashier &amp; Overdue Report (Bad Debt)</h3>

<h5 class="mb-3">1. Overdue Customers Report</h5>
<div class="card shadow-sm mb-4">
    <div class="card-body table-responsive">
        <table class="table table-bordered table-hover align-middle">
            <thead class="table-light">
                <tr>
                    <th>#</th>
                    <th>Customer</th>
                    <th>National ID</th>
                    <th>Address</th>
                    <th>Phone</th>
                    <th>CO</th>
                    <th>Due Date</th>
                    <th>Days Overdue</th>
                    <th>Remaining Balance</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($lateList)): ?>
                    <tr><td colspan="9" class="text-center text-muted">No overdue customers found.</td></tr>
                <?php else: ?>
                    <?php foreach ($lateList as $i => $row): ?>
                        <tr>
                            <td><?= $i + 1 ?></td>
                            <td><?= e($row['customer_name']) ?></td>
                            <td><?= e($row['national_id']) ?></td>
                            <td><?= e($row['address']) ?></td>
                            <td><?= e($row['phone'] ?? '-') ?></td>
                            <td><?= e($row['co_name']) ?></td>
                            <td><?= e($row['next_due_date']) ?></td>
                            <td><span class="badge bg-danger"><?= max(0, (int) $row['days_overdue']) ?> Days</span></td>
                            <td class="fw-bold text-danger">$<?= number_format((float) $row['remaining_balance'], 2) ?></td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<h5 class="mb-3">2. CO Collections &amp; Cashier Verification Report</h5>
<div class="card shadow-sm">
    <div class="card-body table-responsive">
        <table class="table table-bordered table-hover align-middle">
            <thead class="table-light">
                <tr>
                    <th>#</th>
                    <th>Date</th>
                    <th>CO</th>
                    <th>Customer</th>
                    <th>Amount Collected</th>
                    <th>Cashier Status</th>
                    <th>Verified By</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($allCollections)): ?>
                    <tr><td colspan="7" class="text-center text-muted">No collection records available yet.</td></tr>
                <?php else: ?>
                    <?php foreach ($allCollections as $i => $col): ?>
                        <tr>
                            <td><?= $i + 1 ?></td>
                            <td><?= e($col['collection_date']) ?></td>
                            <td><?= e($col['co_name']) ?></td>
                            <td><?= e($col['customer_name']) ?></td>
                            <td class="fw-bold">$<?= number_format((float) $col['amount_collected'], 2) ?></td>
                            <td>
                                <?php if ($col['status'] === 'verified'): ?>
                                    <span class="badge bg-success">Verified</span>
                                <?php else: ?>
                                    <span class="badge bg-warning text-dark">Pending Verification</span>
                                <?php endif; ?>
                            </td>
                            <td><?= e($col['cashier_name'] ?? '-') ?></td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>