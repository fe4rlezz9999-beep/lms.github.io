<?php
require_once __DIR__ . '/../includes/auth_check.php';
require_role(['CO']);
require_once __DIR__ . '/../config/db.php';

$coId = (int) $_SESSION['user_id'];
$selectedLoanId = (int) ($_GET['loan_id'] ?? 0);

$stmtLoans = $pdo->prepare("
    SELECT
        l.id AS loan_id,
        l.loan_type,
        l.loan_amount,
        l.duration_value,
        l.total_payable,
        l.remaining_balance,
        l.status,
        c.full_name AS customer_name,
        c.national_id,
        c.phone
    FROM loans l
    JOIN customers c ON l.customer_id = c.id
    WHERE l.co_id = :co_id
    ORDER BY l.id DESC
");
$stmtLoans->execute(['co_id' => $coId]);
$coLoans = $stmtLoans->fetchAll();

if ($selectedLoanId <= 0 && !empty($coLoans)) {
    $selectedLoanId = (int) $coLoans[0]['loan_id'];
}

$activeLoan = null;
foreach ($coLoans as $loanItem) {
    if ((int) $loanItem['loan_id'] === $selectedLoanId) {
        $activeLoan = $loanItem;
        break;
    }
}

$schedules = [];
$payments = [];

if ($activeLoan !== null) {
    $stmtSched = $pdo->prepare("
        SELECT
            installment_no,
            due_date,
            principal_due,
            interest_due,
            operation_fee_due,
            total_due,
            paid_amount,
            status,
            paid_at
        FROM loan_schedules
        WHERE loan_id = :loan_id
        ORDER BY installment_no ASC
    ");
    $stmtSched->execute(['loan_id' => $selectedLoanId]);
    $schedules = $stmtSched->fetchAll();

    $stmtPay = $pdo->prepare("
        SELECT
            id,
            collection_date,
            amount_collected,
            status,
            verified_at
        FROM collections
        WHERE loan_id = :loan_id AND co_id = :co_id
        ORDER BY collection_date DESC, id DESC
    ");
    $stmtPay->execute([
        'loan_id' => $selectedLoanId,
        'co_id' => $coId,
    ]);
    $payments = $stmtPay->fetchAll();
}

require_once __DIR__ . '/../includes/header.php';
?>

<h3 class="mb-4">Customer Repayment Schedule &amp; Payment History (CO)</h3>

<div class="card shadow-sm mb-4">
    <div class="card-body">
        <form method="GET" class="row g-3 align-items-end">
            <div class="col-md-8">
                <label class="form-label">Select Customer Loan</label>
                <select name="loan_id" class="form-select" onchange="this.form.submit()">
                    <?php if (empty($coLoans)): ?>
                        <option value="">No loans available</option>
                    <?php else: ?>
                        <?php foreach ($coLoans as $ln): ?>
                            <option value="<?= (int) $ln['loan_id'] ?>" <?= ((int) $ln['loan_id'] === $selectedLoanId) ? 'selected' : '' ?>>
                                <?= e($ln['customer_name']) ?> (<?= e($ln['national_id']) ?>) - <?= strtoupper(e($ln['loan_type'])) ?> | Loan: <?= number_format((float) $ln['loan_amount']) ?> KHR | Rem: <?= number_format((float) $ln['remaining_balance']) ?> KHR
                            </option>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </select>
            </div>
            <div class="col-md-4">
                <button type="submit" class="btn btn-primary w-100">View Schedule &amp; History</button>
            </div>
        </form>
    </div>
</div>

<?php if ($activeLoan !== null): ?>
    <div class="row g-3 mb-4">
        <div class="col-md-3">
            <div class="card border-primary shadow-sm">
                <div class="card-body">
                    <div class="text-muted small">Customer</div>
                    <div class="fs-6 fw-bold"><?= e($activeLoan['customer_name']) ?></div>
                    <div class="small text-muted">ID: <?= e($activeLoan['national_id']) ?></div>
                </div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="card border-info shadow-sm">
                <div class="card-body">
                    <div class="text-muted small">Loan Type &amp; Period</div>
                    <div class="fs-6 fw-bold text-uppercase"><?= e($activeLoan['loan_type']) ?> (<?= (int) $activeLoan['duration_value'] ?>)</div>
                    <div class="small text-muted">Principal: <?= number_format((float) $activeLoan['loan_amount']) ?> KHR</div>
                </div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="card border-success shadow-sm">
                <div class="card-body">
                    <div class="text-muted small">Total Payable</div>
                    <div class="fs-6 fw-bold text-success"><?= number_format((float) $activeLoan['total_payable']) ?> KHR</div>
                </div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="card border-danger shadow-sm">
                <div class="card-body">
                    <div class="text-muted small">Remaining Balance</div>
                    <div class="fs-6 fw-bold text-danger"><?= number_format((float) $activeLoan['remaining_balance']) ?> KHR</div>
                </div>
            </div>
        </div>
    </div>

    <h5 class="mb-3">1. Repayment Schedule</h5>
    <div class="card shadow-sm mb-4">
        <div class="card-body table-responsive">
            <table class="table table-bordered table-hover align-middle">
                <thead class="table-light">
                    <tr>
                        <th>#</th>
                        <th>Due Date</th>
                        <th>Principal Due</th>
                        <th>Interest Due</th>
                        <th>Operation Fee</th>
                        <th>Total Due</th>
                        <th>Paid Amount</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($schedules)): ?>
                        <tr><td colspan="8" class="text-center text-muted">No repayment schedule found for this loan.</td></tr>
                    <?php else: ?>
                        <?php foreach ($schedules as $sc): ?>
                            <?php
                                $todayDate = date('Y-m-d');
                                $totalDue = (float) $sc['total_due'];
                                $paidAmount = (float) $sc['paid_amount'];
                                $remainingForRow = round(max(0, $totalDue - $paidAmount), 2);
                                $dueDate = (string) $sc['due_date'];
                                $isFullyPaid = ($sc['status'] === 'paid' || $remainingForRow <= 0.009);
                                $isOverdue = (!$isFullyPaid && $dueDate < $todayDate);
                                $isPaidInAdvance = ($paidAmount > 0 && $dueDate > $todayDate);
                                ?>
                            <tr>
                                <td><?= (int) $sc['installment_no'] ?></td>
                                <td><?= e($sc['due_date']) ?></td>
                                <td><?= number_format((float) $sc['principal_due'], 2) ?></td>
                                <td><?= number_format((float) $sc['interest_due'], 2) ?></td>
                                <td><?= number_format((float) $sc['operation_fee_due'], 2) ?></td>
                                <td class="fw-bold"><?= number_format((float) $sc['total_due'], 2) ?></td>
                                <td class="text-success">
                                    <strong><?= number_format($paidAmount, 2) ?></strong>
                                    
                                    
                                </td>
                                <td>
                                    <?php if ($isFullyPaid): ?>
                                        <?php if ($isPaidInAdvance): ?>
                                            <span class="badge bg-info text-dark">Paid in Advance</span>
                                        <?php else: ?>
                                            <span class="badge bg-success">Paid</span>
                                        <?php endif; ?>
                                    <?php elseif ($isOverdue): ?>
                                        <span class="badge bg-danger">Overdue</span>
                                        <?php if ($paidAmount > 0 && $remainingForRow > 0): ?>
                                            <div class="small text-danger mt-1">Remaining: <?= number_format($remainingForRow, 2) ?></div>
                                        <?php endif; ?>
                                    <?php elseif ($paidAmount > 0): ?>
                                        <?php if ($isPaidInAdvance): ?>
                                            <span class="badge bg-info text-dark">Partial Advance (Remaining: <?= number_format($remainingForRow, 2) ?>)</span>
                                        <?php else: ?>
                                            <span class="badge bg-warning text-dark">Partial (Remaining: <?= number_format($remainingForRow, 2) ?>)</span>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        <span class="badge bg-secondary">Unpaid</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if ($sc['status'] === 'paid'): ?>
                                        <span class="badge bg-success">Paid</span>
                                    <?php elseif ($sc['status'] === 'partial'): ?>
                                        <span class="badge bg-info text-dark">Partial</span>
                                    <?php else: ?>
                                        <span class="badge bg-warning text-dark">Unpaid</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <h5 class="mb-3">2. Payment History</h5>
    <div class="card shadow-sm">
        <div class="card-body table-responsive">
            <table class="table table-bordered table-hover align-middle">
                <thead class="table-light">
                    <tr>
                        <th>#</th>
                        <th>Collection Date</th>
                        <th>Amount Collected</th>
                        <th>Cashier Status</th>
                        <th>Verified At</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($payments)): ?>
                        <tr><td colspan="5" class="text-center text-muted">No payments recorded yet for this loan.</td></tr>
                    <?php else: ?>
                        <?php foreach ($payments as $idx => $pm): ?>
                            <tr>
                                <td><?= $idx + 1 ?></td>
                                <td><?= e($pm['collection_date']) ?></td>
                                <td class="fw-bold text-success"><?= number_format((float) $pm['amount_collected'], 2) ?></td>
                                <td>
                                    <?php if ($pm['status'] === 'verified'): ?>
                                        <span class="badge bg-success">Verified</span>
                                    <?php else: ?>
                                        <span class="badge bg-warning text-dark">Pending Verification</span>
                                    <?php endif; ?>
                                </td>
                                <td><?= e($pm['verified_at'] ?? '-') ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
<?php endif; ?>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>