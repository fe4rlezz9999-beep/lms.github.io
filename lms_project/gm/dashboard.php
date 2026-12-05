<?php
require_once __DIR__ . '/../includes/auth_check.php';
require_role(['GM']);
require_once __DIR__ . '/../config/db.php';

$selectedDate = trim($_GET['date'] ?? date('Y-m-d'));
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $selectedDate)) {
    $selectedDate = date('Y-m-d');
}

// 1. System-wide summary (filtered by $selectedDate for collection & overdue metrics)
$stmtOverall = $pdo->prepare("
    SELECT
        (SELECT COUNT(*) FROM users) AS total_users,
        (SELECT COUNT(*) FROM customers) AS total_customers,
        (SELECT COALESCE(SUM(loan_amount), 0) FROM loans WHERE status != 'completed') AS total_disbursed,
        (SELECT COALESCE(SUM(remaining_balance), 0) FROM loans WHERE status != 'completed') AS total_outstanding,
        (SELECT COALESCE(SUM(amount_collected), 0) FROM collections WHERE collection_date = :sel_date_1) AS selected_collected,
        (SELECT COALESCE(SUM(amount_collected), 0) FROM collections WHERE YEARWEEK(collection_date, 1) = YEARWEEK(:sel_date_2, 1)) AS week_collected,
        (SELECT COALESCE(SUM(amount_collected), 0) FROM collections WHERE YEAR(collection_date) = YEAR(:sel_date_3) AND MONTH(collection_date) = MONTH(:sel_date_4)) AS month_collected,
        (SELECT COUNT(*) FROM loans WHERE status != 'completed' AND remaining_balance > 0 AND (status = 'late' OR next_due_date < :sel_date_5)) AS late_count,
        (SELECT COALESCE(SUM(remaining_balance), 0) FROM loans WHERE status != 'completed' AND remaining_balance > 0 AND (status = 'late' OR next_due_date < :sel_date_6)) AS late_amount
");
$stmtOverall->execute([
    'sel_date_1' => $selectedDate,
    'sel_date_2' => $selectedDate,
    'sel_date_3' => $selectedDate,
    'sel_date_4' => $selectedDate,
    'sel_date_5' => $selectedDate,
    'sel_date_6' => $selectedDate,
]);
$overall = $stmtOverall->fetch();

// 2. Performance report per Credit Officer (CO) for $selectedDate (including overdue per CO)
$stmtCoPerf = $pdo->prepare("
    SELECT
        u.id,
        u.full_name AS co_name,
        u.username,
        COUNT(DISTINCT c.id) AS customer_count,
        COALESCE(SUM(CASE WHEN l.status != 'completed' THEN l.loan_amount ELSE 0 END), 0) AS active_loan_amount,
        COALESCE(SUM(CASE WHEN l.status != 'completed' THEN l.remaining_balance ELSE 0 END), 0) AS remaining_amount,
        COALESCE((
            SELECT SUM(col.amount_collected)
            FROM collections col
            WHERE col.co_id = u.id AND col.collection_date = :sel_date_col
        ), 0) AS collected_on_date,
        COALESCE((
            SELECT SUM(col.amount_collected)
            FROM collections col
            WHERE col.co_id = u.id AND col.collection_date = :sel_date_ver AND col.status = 'verified'
        ), 0) AS verified_on_date,
        COALESCE((
            SELECT COUNT(*)
            FROM loans l2
            JOIN customers c2 ON l2.customer_id = c2.id
            WHERE c2.co_id = u.id
              AND l2.status != 'completed'
              AND l2.remaining_balance > 0
              AND (l2.status = 'late' OR l2.next_due_date < :sel_date_late_cnt)
        ), 0) AS overdue_count,
        COALESCE((
            SELECT SUM(l2.remaining_balance)
            FROM loans l2
            JOIN customers c2 ON l2.customer_id = c2.id
            WHERE c2.co_id = u.id
              AND l2.status != 'completed'
              AND l2.remaining_balance > 0
              AND (l2.status = 'late' OR l2.next_due_date < :sel_date_late_amt)
        ), 0) AS overdue_amount
    FROM users u
    LEFT JOIN customers c ON u.id = c.co_id
    LEFT JOIN loans l ON c.id = l.customer_id
    WHERE u.role = 'CO'
    GROUP BY u.id, u.full_name, u.username
    ORDER BY u.full_name ASC
");
$stmtCoPerf->execute([
    'sel_date_col'      => $selectedDate,
    'sel_date_ver'      => $selectedDate,
    'sel_date_late_cnt' => $selectedDate,
    'sel_date_late_amt' => $selectedDate,
]);
$coPerfList = $stmtCoPerf->fetchAll();

// 3. Collections and cashier verifications for $selectedDate
$stmtRecent = $pdo->prepare("
    SELECT
        col.id,
        col.collection_date,
        u.full_name AS co_name,
        c.full_name AS customer_name,
        col.amount_collected,
        col.status,
        cs.full_name AS cashier_name,
        col.verified_at
    FROM collections col
    JOIN users u ON col.co_id = u.id
    JOIN loans l ON col.loan_id = l.id
    JOIN customers c ON l.customer_id = c.id
    LEFT JOIN users cs ON col.verified_by = cs.id
    WHERE col.collection_date = :sel_date_list
    ORDER BY col.id DESC
");
$stmtRecent->execute(['sel_date_list' => $selectedDate]);
$recentCollections = $stmtRecent->fetchAll();

require_once __DIR__ . '/../includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-4">
    <h3 class="mb-0">General Manager Dashboard (GM)</h3>
    <a href="<?= BASE_URL ?>/gm/manage_users.php" class="btn btn-primary btn-sm">+ Manage Staff Accounts</a>
</div>

<div class="card shadow-sm mb-4">
    <div class="card-body">
        <form method="GET" class="row g-3 align-items-end">
            <div class="col-md-4">
                <label class="form-label fw-bold">Select Date to View Collections &amp; Overdue</label>
                <input type="date" name="date" class="form-control" value="<?= e($selectedDate) ?>">
            </div>
            <div class="col-md-4 d-flex gap-2">
                <button type="submit" class="btn btn-primary">Filter Date</button>
                <a href="<?= BASE_URL ?>/gm/dashboard.php" class="btn btn-outline-secondary">Today</a>
            </div>
        </form>
    </div>
</div>

<div class="row g-3 mb-4">
    <div class="col-md-3">
        <div class="card border-dark shadow-sm">
            <div class="card-body">
                <div class="text-muted small">Total Customers / Staff</div>
                <div class="fs-4 fw-bold text-dark"><?= (int) $overall['total_customers'] ?> Customers</div>
                <div class="small text-muted">Staff: <?= (int) $overall['total_users'] ?> Users</div>
            </div>
        </div>
    </div>
    <div class="col-md-3">
        <div class="card border-primary shadow-sm">
            <div class="card-body">
                <div class="text-muted small">Active Loan Portfolio</div>
                <div class="fs-4 fw-bold text-primary"><?= number_format((float) $overall['total_disbursed'], 2) ?> KHR</div>
                <div class="small text-muted">Remaining: <?= number_format((float) $overall['total_outstanding'], 2) ?> KHR</div>
            </div>
        </div>
    </div>
    <div class="col-md-3">
        <div class="card border-success shadow-sm">
            <div class="card-body">
                <div class="text-muted small">Collected (<?= e($selectedDate) ?>)</div>
                <div class="fs-4 fw-bold text-success"><?= number_format((float) $overall['selected_collected'], 2) ?> KHR</div>
                <div class="small text-muted">
                    Week: <?= number_format((float) $overall['week_collected'], 2) ?> KHR | Month: <?= number_format((float) $overall['month_collected'], 2) ?> KHR
                </div>
            </div>
        </div>
    </div>
    <div class="col-md-3">
        <div class="card border-danger shadow-sm">
            <div class="card-body">
                <div class="text-muted small">Overdue Loan Cases (as of <?= e($selectedDate) ?>)</div>
                <div class="fs-3 fw-bold text-danger"><?= (int) $overall['late_count'] ?> Cases</div>
                <div class="small text-danger fw-semibold"><?= number_format((float) $overall['late_amount'], 2) ?> KHR</div>
            </div>
        </div>
    </div>
</div>

<h5 class="mb-3">Credit Officer (CO) Performance &amp; Cashier Verification (<?= e($selectedDate) ?>)</h5>
<div class="card shadow-sm mb-4">
    <div class="card-body table-responsive">
        <table class="table table-bordered table-hover align-middle">
            <thead class="table-light">
                <tr>
                    <th>#</th>
                    <th>CO Name</th>
                    <th>Username</th>
                    <th>Customers</th>
                    <th>Active Loans</th>
                    <th>Remaining</th>
                    <th>Collected (<?= e($selectedDate) ?>)</th>
                    <th>Cashier Verified</th>
                    <th>Overdue (Cases / Amount)</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($coPerfList as $i => $co): ?>
                    <tr>
                        <td><?= $i + 1 ?></td>
                        <td><?= e($co['co_name']) ?></td>
                        <td><code><?= e($co['username']) ?></code></td>
                        <td><?= (int) $co['customer_count'] ?></td>
                        <td><?= number_format((float) $co['active_loan_amount'], 2) ?> KHR</td>
                        <td class="fw-bold"><?= number_format((float) $co['remaining_amount'], 2) ?> KHR</td>
                        <td class="text-primary fw-bold"><?= number_format((float) $co['collected_on_date'], 2) ?> KHR</td>
                        <td class="text-success fw-bold"><?= number_format((float) $co['verified_on_date'], 2) ?> KHR</td>
                        <td class="text-danger fw-bold">
                            <?= (int) $co['overdue_count'] ?> Cases
                            <div class="small fw-normal"><?= number_format((float) $co['overdue_amount'], 2) ?> KHR</div>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<h5 class="mb-3">Collections &amp; Verifications (<?= e($selectedDate) ?>)</h5>
<div class="card shadow-sm">
    <div class="card-body table-responsive">
        <table class="table table-bordered table-sm align-middle">
            <thead class="table-light">
                <tr>
                    <th>#</th>
                    <th>Date</th>
                    <th>CO</th>
                    <th>Customer</th>
                    <th>Amount</th>
                    <th>Status</th>
                    <th>Cashier</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($recentCollections)): ?>
                    <tr><td colspan="7" class="text-center text-muted">No collection records for <?= e($selectedDate) ?>.</td></tr>
                <?php else: ?>
                    <?php foreach ($recentCollections as $i => $rc): ?>
                        <tr>
                            <td><?= $i + 1 ?></td>
                            <td><?= e($rc['collection_date']) ?></td>
                            <td><?= e($rc['co_name']) ?></td>
                            <td><?= e($rc['customer_name']) ?></td>
                            <td class="fw-bold"><?= number_format((float) $rc['amount_collected'], 2) ?> KHR</td>
                            <td>
                                <?php if ($rc['status'] === 'verified'): ?>
                                    <span class="badge bg-success">Verified</span>
                                <?php else: ?>
                                    <span class="badge bg-warning text-dark">Pending Verification</span>
                                <?php endif; ?>
                            </td>
                            <td><?= e($rc['cashier_name'] ?? '-') ?></td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>