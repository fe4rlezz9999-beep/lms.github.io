<?php
require_once __DIR__ . '/../includes/auth_check.php';
require_role(['CS']);
require_once __DIR__ . '/../config/db.php';

// 1. Total amount collected by COs today (both pending settlement and verified)
$stmtToday = $pdo->query("
    SELECT
        COALESCE(SUM(amount_collected), 0) AS today_total,
        COALESCE(SUM(CASE WHEN status = 'pending_verify' THEN amount_collected ELSE 0 END), 0) AS pending_total,
        COALESCE(SUM(CASE WHEN status = 'verified' THEN amount_collected ELSE 0 END), 0) AS verified_total
    FROM collections
    WHERE collection_date = CURDATE()
");
$todaySummary = $stmtToday->fetch();

// 2. All CO customers whose due date is today or overdue (next_due_date <= today)
$stmtDue = $pdo->query("
    SELECT
        l.id AS loan_id,
        c.full_name AS customer_name,
        c.national_id,
        c.address,
        c.phone,
        u.full_name AS co_name,
        l.next_due_date,
        l.remaining_balance,
        l.status
    FROM loans l
    JOIN customers c ON l.customer_id = c.id
    JOIN users u ON l.co_id = u.id
    WHERE l.status != 'completed'
      AND l.remaining_balance > 0
      AND l.next_due_date <= CURDATE()
    ORDER BY l.next_due_date ASC, u.full_name ASC
");
$dueCustomers = $stmtDue->fetchAll();

// 3. Today's CO collections (detailed by CO)
$stmtTodayList = $pdo->query("
    SELECT
        col.id,
        u.full_name AS co_name,
        c.full_name AS customer_name,
        col.amount_collected,
        col.status
    FROM collections col
    JOIN users u ON col.co_id = u.id
    JOIN loans l ON col.loan_id = l.id
    JOIN customers c ON l.customer_id = c.id
    WHERE col.collection_date = CURDATE()
    ORDER BY col.id DESC
");
$todayCollections = $stmtTodayList->fetchAll();

// --- ចាប់ផ្តើមដាក់កូដ ទី ១ នៅត្រង់នេះ ---
$selectedDate = trim($_GET['date'] ?? date('Y-m-d'));
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $selectedDate)) {
    $selectedDate = date('Y-m-d');
}

$stmtCoSummary = $pdo->prepare("
    SELECT
        u.id AS co_id,
        u.full_name AS co_name,
        COUNT(col.id) AS tx_count,
        COALESCE(SUM(CASE WHEN col.status IN ('pending', 'pending_verify') THEN col.amount_collected ELSE 0 END), 0) AS pending_amount,
        COALESCE(SUM(CASE WHEN col.status = 'verified' THEN col.amount_collected ELSE 0 END), 0) AS verified_amount,
        COALESCE(SUM(col.amount_collected), 0) AS total_collected
    FROM users u
    LEFT JOIN collections col
        ON u.id = col.co_id
        AND col.collection_date = :selected_date
    WHERE u.role = 'CO'
    GROUP BY u.id, u.full_name
    ORDER BY total_collected DESC, u.full_name ASC
");
$stmtCoSummary->execute(['selected_date' => $selectedDate]);
$coSummaryList = $stmtCoSummary->fetchAll();
// --- ចប់កូដ ទី ១ ---

require_once __DIR__ . '/../includes/header.php';
?>

<h3 class="mb-4">Cashier Dashboard</h3>

<div class="row g-3 mb-4">
    <div class="col-md-4">
        <div class="card border-primary shadow-sm">
            <div class="card-body">
                <div class="text-muted small">Total Collected by CO Today</div>
                <div class="fs-3 fw-bold text-primary"><?= number_format((float) $todaySummary['today_total'], 2) ?> KHR</div>
            </div>
        </div>
    </div>
    <div class="col-md-4">
        <div class="card border-warning shadow-sm">
            <div class="card-body">
                <div class="text-muted small">Pending Settlement Verification</div>
                <div class="fs-3 fw-bold text-warning"><?= number_format((float) $todaySummary['pending_total'], 2) ?> KHR</div>
            </div>
        </div>
    </div>
    <div class="col-md-4">
        <div class="card border-success shadow-sm">
            <div class="card-body">
                <div class="text-muted small">Settled / Verified Today</div>
                <div class="fs-3 fw-bold text-success"><?= number_format((float) $todaySummary['verified_total'], 2) ?> KHR</div>
            </div>
        </div>
    </div>
</div>
<div class="card shadow-sm mb-4">
    <div class="card-body">
        <form method="GET" class="row g-3 align-items-end">
            <div class="col-md-4">
                <label class="form-label fw-bold">Select Date to View Collections</label>
                <input type="date" name="date" class="form-control" value="<?= e($selectedDate) ?>">
            </div>
            <div class="col-md-3 d-flex gap-2">
                <button type="submit" class="btn btn-primary">Filter Date</button>
                <a href="<?= BASE_URL ?>/cashier/dashboard.php" class="btn btn-outline-secondary">Today</a>
            </div>
        </form>
    </div>
</div>

<div class="card shadow-sm mb-4">
    <div class="card-header bg-primary text-white">
        CO Collection Summary (<?= e($selectedDate) ?>)
    </div>
    <div class="card-body table-responsive">
        <table class="table table-bordered table-hover align-middle mb-0">
            <thead class="table-light">
                <tr>
                    <th>#</th>
                    <th>Credit Officer (CO)</th>
                    <th>Transactions</th>
                    <th>Pending Settlement</th>
                    <th>Settled / Verified</th>
                    <th>Total Collected</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($coSummaryList)): ?>
                    <tr>
                        <td colspan="6" class="text-center text-muted">No Credit Officers found.</td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($coSummaryList as $idx => $row): ?>
                        <tr>
                            <td><?= $idx + 1 ?></td>
                            <td class="fw-bold"><?= e($row['co_name']) ?></td>
                            <td><?= (int) $row['tx_count'] ?></td>
                            <td class="text-warning fw-bold"><?= number_format((float) $row['pending_amount'], 2) ?> KHR</td>
                            <td class="text-success fw-bold"><?= number_format((float) $row['verified_amount'], 2) ?> KHR</td>
                            <td class="text-primary fw-bold"><?= number_format((float) $row['total_collected'], 2) ?> KHR</td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>
<div class="d-flex justify-content-between align-items-center mb-3">
    <h5 class="mb-0">CO Customers Due Today or Overdue</h5>
    <a href="<?= BASE_URL ?>/cashier/close_settlement.php" class="btn btn-primary btn-sm">Verify &amp; Close Settlement</a>
</div>

<div class="card shadow-sm mb-4">
    <div class="card-body table-responsive">
        <table class="table table-bordered table-hover align-middle">
            <thead class="table-light">
                <tr>
                    <th>#</th>
                    <th>Customer Name</th>
                    <th>National ID</th>
                    <th>Address</th>
                    <th>Credit Officer (CO)</th>
                    <th>Due Date</th>
                    <th>Remaining Balance</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($dueCustomers)): ?>
                    <tr><td colspan="7" class="text-center text-muted">No customers due today.</td></tr>
                <?php else: ?>
                    <?php foreach ($dueCustomers as $i => $dc): ?>
                        <tr>
                            <td><?= $i + 1 ?></td>
                            <td><?= e($dc['customer_name']) ?></td>
                            <td><?= e($dc['national_id']) ?></td>
                            <td><?= e($dc['address']) ?></td>
                            <td><?= e($dc['co_name']) ?></td>
                            <td>
                                <?= e($dc['next_due_date']) ?>
                                <?php if ($dc['next_due_date'] < date('Y-m-d')): ?>
                                    <span class="badge bg-danger ms-1">Overdue</span>
                                <?php else: ?>
                                    <span class="badge bg-info text-dark ms-1">Due Today</span>
                                <?php endif; ?>
                            </td>
                            <td class="fw-bold">$<?= number_format((float) $dc['remaining_balance'], 2) ?></td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<div class="card shadow-sm">
    <div class="card-header bg-dark text-white">Today's CO Collections</div>
    <div class="card-body table-responsive">
        <table class="table table-bordered table-sm align-middle">
            <thead class="table-light">
                <tr>
                    <th>#</th>
                    <th>CO</th>
                    <th>Customer</th>
                    <th>Amount</th>
                    <th>Status</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($todayCollections)): ?>
                    <tr><td colspan="5" class="text-center text-muted">No collections recorded today yet.</td></tr>
                <?php else: ?>
                    <?php foreach ($todayCollections as $i => $tc): ?>
                        <tr>
                            <td><?= $i + 1 ?></td>
                            <td><?= e($tc['co_name']) ?></td>
                            <td><?= e($tc['customer_name']) ?></td>
                            <td class="fw-bold">$<?= number_format((float) $tc['amount_collected'], 2) ?></td>
                            <td>
                                <?php if ($tc['status'] === 'verified'): ?>
                                    <span class="badge bg-success">Settled</span>
                                <?php else: ?>
                                    <span class="badge bg-warning text-dark">Pending Settlement</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>