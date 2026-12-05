<?php

require_once __DIR__ . '/../includes/auth_check.php';
require_role(['CO']);
require_once __DIR__ . '/../config/db.php';

$coId = (int) $_SESSION['user_id'];

// 1. Total customers assigned to this CO
$stmt = $pdo->prepare('SELECT COUNT(*) AS total_customers FROM customers WHERE co_id = :co_id');
$stmt->execute(['co_id' => $coId]);
$totalCustomers = (int) $stmt->fetchColumn();

// 2. Total active loan amount and remaining balance for this CO
$stmt = $pdo->prepare("
    SELECT
        COALESCE(SUM(loan_amount), 0) AS total_loan_amount,
        COALESCE(SUM(remaining_balance), 0) AS total_remaining
    FROM loans
    WHERE co_id = :co_id AND status != 'completed'
");
$stmt->execute(['co_id' => $coId]);
$loanSummary = $stmt->fetch();

// 3. Overdue / late loan count (status = 'late' or next_due_date past today)
$stmt = $pdo->prepare("
    SELECT COUNT(*) AS late_count
    FROM loans
    WHERE co_id = :co_id
      AND status != 'completed'
      AND (status = 'late' OR next_due_date < CURDATE())
");
$stmt->execute(['co_id' => $coId]);
$lateCount = (int) $stmt->fetchColumn();

// 4. Amount collected today by this CO
$stmt = $pdo->prepare("
    SELECT
        COALESCE(SUM(amount_collected), 0) AS today_total,
        COALESCE(SUM(CASE WHEN status = 'pending_verify' THEN amount_collected ELSE 0 END), 0) AS today_pending,
        COALESCE(SUM(CASE WHEN status = 'verified' THEN amount_collected ELSE 0 END), 0) AS today_verified
    FROM collections
    WHERE co_id = :co_id AND collection_date = CURDATE()
");
$stmt->execute(['co_id' => $coId]);
$todayCol = $stmt->fetch();

// 5. List of customers and loans assigned to this CO
$stmt = $pdo->prepare("
    SELECT
        l.id AS loan_id,
        c.full_name,
        c.national_id,
        c.address,
        c.phone,
        l.loan_type,
        l.loan_amount,
        l.duration_months,
        l.total_payable,
        l.remaining_balance,
        l.next_due_date,
        l.status
    FROM loans l
    JOIN customers c ON l.customer_id = c.id
    WHERE l.co_id = :co_id
    ORDER BY l.created_at DESC
");
$stmt->execute(['co_id' => $coId]);
$loans = $stmt->fetchAll();

require_once __DIR__ . '/../includes/header.php';
?>

<h3 class="mb-4">Credit Officer Dashboard (CO)</h3>

<div class="row g-3 mb-4">
    <div class="col-md-3">
        <div class="card border-primary shadow-sm">
            <div class="card-body">
                <div class="text-muted small">Assigned Customers</div>
                <div class="fs-3 fw-bold text-primary"><?= number_format($totalCustomers) ?> Customers</div>
            </div>
        </div>
    </div>
    <div class="col-md-3">
        <div class="card border-success shadow-sm">
            <div class="card-body">
                <div class="text-muted small">Active Loan Portfolio</div>
                <div class="fs-4 fw-bold text-success"><?= number_format((float) $loanSummary['total_loan_amount'], 2) ?> KHR</div>
                <div class="small text-muted">Remaining: <?= number_format((float) $loanSummary['total_remaining'], 2) ?> KHR</div>
            </div>
        </div>
    </div>
    <div class="col-md-3">
        <div class="card border-danger shadow-sm">
            <div class="card-body">
                <div class="text-muted small">Late / Overdue Cases</div>
                <div class="fs-3 fw-bold text-danger"><?= number_format($lateCount) ?> Cases</div>
            </div>
        </div>
    </div>
    <div class="col-md-3">
        <div class="card border-info shadow-sm">
            <div class="card-body">
                <div class="text-muted small">Collected Today</div>
                <div class="fs-4 fw-bold text-info"><?= number_format((float) $todayCol['today_total'], 2) ?> KHR</div>
                <div class="small text-muted">
                    Pending Verification: <?= number_format((float) $todayCol['today_pending'], 2) ?> KHR
                </div>
            </div>
        </div>
    </div>
</div>

<div class="d-flex justify-content-between align-items-center mb-3">
    <h5 class="mb-0">Assigned Customers &amp; Loans</h5>
    
    <div>
        <a href="<?= BASE_URL ?>/co/daily_report.php" class="btn btn-warning btn-sm fw-bold">Daily Collection &amp; Unpaid</a>
        <a href="<?= BASE_URL ?>/co/add_customer.php" class="btn btn-primary btn-sm">+ Add New Customer</a>
        <a href="<?= BASE_URL ?>/co/my_customers.php" class="btn btn-outline-primary">
            My Customers (All)
        </a>
        
    </div>
</div>

<div class="card shadow-sm">
    <div class="card-body table-responsive">
        <table class="table table-bordered table-hover align-middle">
            <thead class="table-light">
                <tr>
                    <th>#</th>
                    <th>Customer Name</th>
                    <th>National ID</th>
                    <th>Address</th>
                    <th>Loan Type</th>
                    <th>Loan Amount</th>
                    <th>Duration</th>
                    <th>Remaining</th>
                    <th>Next Due Date</th>
                    <th>Status</th>
                    <th>Action</th>
                </tr>
            </thead>
            <tbody>
                <?php
                $today = date('Y-m-d');
                $dueTodayLoans = array_filter($loans ?? [], function ($item) use ($today) {
                    $due = $item['next_due_date'] ?? '';
                    $st  = $item['status'] ?? '';
                    return $st !== 'completed' && $due !== '' && $due <= $today;
                });
                ?>

                <?php if (empty($dueTodayLoans)): ?>
                    <tr><td colspan="11" class="text-center text-muted">No customers due for payment today.</td></tr>
                <?php else: ?>
                    <?php $i = 0; foreach ($dueTodayLoans as $row): ?>
                        <?php
                        $dueDate  = $row['next_due_date'] ?? '';
                        $loanType = $row['loan_type'] ?? $row['payment_type'] ?? 'General';
                        $isLate   = (
                            $row['status'] !== 'completed' &&
                            ($row['status'] === 'late' || ($dueDate !== '' && $dueDate < date('Y-m-d')))
                        );
                        ?>
                        <tr>
                            <td><?= ++$i ?></td>
                            <td><?= e($row['full_name']) ?></td>
                            <td><?= e($row['national_id']) ?></td>
                            <td><?= e($row['address']) ?></td>
                            <td><span class="badge bg-light text-dark border"><?= e($loanType) ?></span></td>
                            <td><?= number_format((float) $row['loan_amount'], 2) ?> KHR</td>
                            <td><?= (int) $row['duration_months'] ?> Months</td>
                            <td class="fw-bold"><?= number_format((float) $row['remaining_balance'], 2) ?> KHR</td>
                            <td><?= e($row['next_due_date']) ?></td>
                            <td>
                                <?php if ($row['status'] === 'completed'): ?>
                                    <span class="badge bg-secondary">Completed</span>
                                <?php elseif ($isLate): ?>
                                    <span class="badge bg-danger">Late</span>
                                <?php else: ?>
                                    <span class="badge bg-success">Normal</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <div class="d-flex gap-1">
                                    <?php if ($row['status'] !== 'completed' && (float) $row['remaining_balance'] > 0): ?>
                                        <a href="<?= BASE_URL ?>/co/collect_payment.php?loan_id=<?= (int) ($row['loan_id'] ?? $row['id']) ?>" class="btn btn-success btn-sm">
                                            Collect Payment
                                        </a>
                                    <?php endif; ?>
                                    <a href="<?= BASE_URL ?>/co/schedule_history.php?loan_id=<?= (int) ($row['loan_id'] ?? $row['id']) ?>" class="btn btn-info btn-sm text-white">
                                        Schedule &amp; History
                                    </a>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>