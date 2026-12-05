<?php
require_once __DIR__ . '/../includes/auth_check.php';
require_role(['BD']);
require_once __DIR__ . '/../config/db.php';

// 1. Total collections summary (Daily / Weekly / Monthly)
$stmtStats = $pdo->query("
    SELECT
        COALESCE(SUM(CASE WHEN collection_date = CURDATE() THEN amount_collected ELSE 0 END), 0) AS daily_total,
        COALESCE(SUM(CASE WHEN YEARWEEK(collection_date, 1) = YEARWEEK(CURDATE(), 1) THEN amount_collected ELSE 0 END), 0) AS weekly_total,
        COALESCE(SUM(CASE WHEN YEAR(collection_date) = YEAR(CURDATE()) AND MONTH(collection_date) = MONTH(CURDATE()) THEN amount_collected ELSE 0 END), 0) AS monthly_total,
        COALESCE(SUM(CASE WHEN collection_date = CURDATE() AND status = 'verified' THEN amount_collected ELSE 0 END), 0) AS today_verified
    FROM collections
");
$stats = $stmtStats->fetch();

// 2. Late / overdue loans count and remaining balance
$stmtLateSummary = $pdo->query("
    SELECT
        COUNT(*) AS late_loans_count,
        COALESCE(SUM(remaining_balance), 0) AS late_remaining_balance
    FROM loans
    WHERE status != 'completed'
      AND remaining_balance > 0
      AND (status = 'late' OR next_due_date < CURDATE())
");
$lateSummary = $stmtLateSummary->fetch();

// 3. Detailed list of late / overdue customers
$stmtLateList = $pdo->query("
    SELECT
        l.id AS loan_id,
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
$lateLoans = $stmtLateList->fetchAll();

// 4. Summary report by CO and Cashier (Today)
$stmtCoCashier = $pdo->query("
    SELECT
        u.full_name AS co_name,
        COALESCE(SUM(col.amount_collected), 0) AS collected_today,
        COALESCE(SUM(CASE WHEN col.status = 'verified' THEN col.amount_collected ELSE 0 END), 0) AS cashier_verified_today,
        MAX(cs.full_name) AS cashier_name
    FROM users u
    LEFT JOIN collections col ON u.id = col.co_id AND col.collection_date = CURDATE()
    LEFT JOIN users cs ON col.verified_by = cs.id
    WHERE u.role = 'CO'
    GROUP BY u.id, u.full_name
    ORDER BY u.full_name ASC
");
$coCashierReport = $stmtCoCashier->fetchAll();

require_once __DIR__ . '/../includes/header.php';
?>

<h3 class="mb-4">Bad Debt Dashboard (BD)</h3>

<div class="row g-3 mb-4">
    <div class="col-md-3">
        <div class="card border-primary shadow-sm">
            <div class="card-body">
                <div class="text-muted small">Collected Today</div>
                <div class="fs-4 fw-bold text-primary"><?= number_format((float) $stats['daily_total'], 2) ?> KHR</div>
                <div class="small text-muted">Cashier Verified: <?= number_format((float) $stats['today_verified'], 2) ?> KHR</div>
            </div>
        </div>
    </div>
    <div class="col-md-3">
        <div class="card border-info shadow-sm">
            <div class="card-body">
                <div class="text-muted small">Collected This Week</div>
                <div class="fs-4 fw-bold text-info"><?= number_format((float) $stats['weekly_total'], 2) ?> KHR</div>
            </div>
        </div>
    </div>
    <div class="col-md-3">
        <div class="card border-success shadow-sm">
            <div class="card-body">
                <div class="text-muted small">Collected This Month</div>
                <div class="fs-4 fw-bold text-success"><?= number_format((float) $stats['monthly_total'], 2) ?> KHR</div>
            </div>
        </div>
    </div>
    <div class="col-md-3">
        <div class="card border-danger shadow-sm">
            <div class="card-body">
                <div class="text-muted small">Overdue Loans (<?= (int) $lateSummary['late_loans_count'] ?> Cases)</div>
                <div class="fs-4 fw-bold text-danger"><?= number_format((float) $lateSummary['late_remaining_balance'], 2) ?> KHR</div>
            </div>
        </div>
    </div>
</div>

<h5 class="mb-3">Late / Overdue Customers Report</h5>
<div class="card shadow-sm mb-4">
    <div class="card-body table-responsive">
        <table class="table table-bordered table-hover align-middle">
            <thead class="table-light">
                <tr>
                    <th>#</th>
                    <th>Customer Name</th>
                    <th>National ID</th>
                    <th>Address</th>
                    <th>Assigned CO</th>
                    <th>Due Date</th>
                    <th>Days Overdue</th>
                    <th>Remaining Balance</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($lateLoans)): ?>
                    <tr><td colspan="8" class="text-center text-muted">No overdue customers found.</td></tr>
                <?php else: ?>
                    <?php foreach ($lateLoans as $i => $ll): ?>
                        <?php $daysOver = max(0, (int) $ll['days_overdue']); ?>
                        <tr>
                            <td><?= $i + 1 ?></td>
                            <td><?= e($ll['customer_name']) ?></td>
                            <td><?= e($ll['national_id']) ?></td>
                            <td><?= e($ll['address']) ?></td>
                            <td><?= e($ll['co_name']) ?></td>
                            <td><?= e($ll['next_due_date']) ?></td>
                            <td><span class="badge bg-danger"><?= $daysOver ?> Days</span></td>
                            <td class="fw-bold text-danger"><?= number_format((float) $ll['remaining_balance'], 2) ?> KHR</td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<h5 class="mb-3">CO &amp; Cashier Comparison Report (Today)</h5>
<div class="card shadow-sm">
    <div class="card-body table-responsive">
        <table class="table table-bordered align-middle">
            <thead class="table-light">
                <tr>
                    <th>#</th>
                    <th>Credit Officer (CO)</th>
                    <th>Collected Today by CO</th>
                    <th>Cashier Verified</th>
                    <th>Verified By Cashier</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($coCashierReport as $i => $r): ?>
                    <tr>
                        <td><?= $i + 1 ?></td>
                        <td><?= e($r['co_name']) ?></td>
                        <td class="fw-bold"><?= number_format((float) $r['collected_today'], 2) ?> KHR</td>
                        <td class="text-success fw-bold"><?= number_format((float) $r['cashier_verified_today'], 2) ?> KHR</td>
                        <td><?= e($r['cashier_name'] ?? 'Not yet verified') ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>