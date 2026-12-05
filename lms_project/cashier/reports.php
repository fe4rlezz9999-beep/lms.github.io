<?php
require_once __DIR__ . '/../includes/auth_check.php';
require_role(['CS']);
require_once __DIR__ . '/../config/db.php';

// Summary report for Today / This Week / This Month
$stmtStats = $pdo->query("
    SELECT
        COALESCE(SUM(CASE WHEN collection_date = CURDATE() THEN amount_collected ELSE 0 END), 0) AS daily_total,
        COALESCE(SUM(CASE WHEN YEARWEEK(collection_date, 1) = YEARWEEK(CURDATE(), 1) THEN amount_collected ELSE 0 END), 0) AS weekly_total,
        COALESCE(SUM(CASE WHEN YEAR(collection_date) = YEAR(CURDATE()) AND MONTH(collection_date) = MONTH(CURDATE()) THEN amount_collected ELSE 0 END), 0) AS monthly_total
    FROM collections
");
$stats = $stmtStats->fetch();

// Detailed report by date and CO
$stmtDetail = $pdo->query("
    SELECT
        col.collection_date,
        u.full_name AS co_name,
        COUNT(col.id) AS tx_count,
        COALESCE(SUM(col.amount_collected), 0) AS total_amount,
        COALESCE(SUM(CASE WHEN col.status = 'verified' THEN col.amount_collected ELSE 0 END), 0) AS verified_amount
    FROM collections col
    JOIN users u ON col.co_id = u.id
    GROUP BY col.collection_date, u.id, u.full_name
    ORDER BY col.collection_date DESC, u.full_name ASC
");
$details = $stmtDetail->fetchAll();

require_once __DIR__ . '/../includes/header.php';
?>

<h3 class="mb-4">Collection Summary Report (Daily / Weekly / Monthly)</h3>

<div class="row g-3 mb-4">
    <div class="col-md-4">
        <div class="card border-primary shadow-sm">
            <div class="card-body">
                <div class="text-muted small">Collected Today (Daily)</div>
                <div class="fs-3 fw-bold text-primary">$<?= number_format((float) $stats['daily_total'], 2) ?></div>
            </div>
        </div>
    </div>
    <div class="col-md-4">
        <div class="card border-info shadow-sm">
            <div class="card-body">
                <div class="text-muted small">Collected This Week (Weekly)</div>
                <div class="fs-3 fw-bold text-info">$<?= number_format((float) $stats['weekly_total'], 2) ?></div>
            </div>
        </div>
    </div>
    <div class="col-md-4">
        <div class="card border-success shadow-sm">
            <div class="card-body">
                <div class="text-muted small">Collected This Month (Monthly)</div>
                <div class="fs-3 fw-bold text-success">$<?= number_format((float) $stats['monthly_total'], 2) ?></div>
            </div>
        </div>
    </div>
</div>

<div class="card shadow-sm">
    <div class="card-header bg-dark text-white">Collection Summary by Date &amp; CO</div>
    <div class="card-body table-responsive">
        <table class="table table-bordered table-hover align-middle">
            <thead class="table-light">
                <tr>
                    <th>#</th>
                    <th>Date</th>
                    <th>Credit Officer (CO)</th>
                    <th>Transactions</th>
                    <th>Total Collected</th>
                    <th>Settled / Verified</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($details)): ?>
                    <tr><td colspan="6" class="text-center text-muted">No collection report data available yet.</td></tr>
                <?php else: ?>
                    <?php foreach ($details as $i => $d): ?>
                        <tr>
                            <td><?= $i + 1 ?></td>
                            <td><?= e($d['collection_date']) ?></td>
                            <td><?= e($d['co_name']) ?></td>
                            <td><?= (int) $d['tx_count'] ?></td>
                            <td class="fw-bold">$<?= number_format((float) $d['total_amount'], 2) ?></td>
                            <td class="text-success fw-bold">$<?= number_format((float) $d['verified_amount'], 2) ?></td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>