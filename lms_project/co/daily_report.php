<?php
require_once __DIR__ . '/../includes/auth_check.php';
require_role(['CO']);
require_once __DIR__ . '/../config/db.php';

$coId = (int) $_SESSION['user_id'];
$selectedDate = trim($_GET['date'] ?? date('Y-m-d'));
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $selectedDate)) {
    $selectedDate = date('Y-m-d');
}

// 1. Fetch collections recorded on the selected date along with loan ratios to split Principal, Interest, and Operation Fee
$stmtCollected = $pdo->prepare("
    SELECT
        col.id AS collection_id,
        col.collection_date,
        col.amount_collected,
        col.status AS collection_status,
        l.id AS loan_id,
        l.loan_type,
        l.loan_amount,
        l.total_interest_amount,
        l.operation_fee_amount,
        l.total_payable,
        c.full_name AS customer_name,
        c.phone
    FROM collections col
    JOIN loans l ON col.loan_id = l.id
    JOIN customers c ON l.customer_id = c.id
    WHERE col.co_id = :co_id
      AND col.collection_date = :selected_date
    ORDER BY col.id DESC
");
$stmtCollected->execute([
    'co_id' => $coId,
    'selected_date' => $selectedDate,
]);
$collectedList = $stmtCollected->fetchAll();

$sumPrincipal = 0.0;
$sumInterest = 0.0;
$sumOpFee = 0.0;
$sumTotalCollected = 0.0;

foreach ($collectedList as &$item) {
    $amt = (float) $item['amount_collected'];
    $totalPayable = (float) $item['total_payable'];

    if ($totalPayable > 0) {
        $pRatio = (float) $item['loan_amount'] / $totalPayable;
        $iRatio = (float) $item['total_interest_amount'] / $totalPayable;

        $pPart = round($amt * $pRatio, 2);
        $iPart = round($amt * $iRatio, 2);
        $oPart = round($amt - $pPart - $iPart, 2);
    } else {
        $pPart = $amt;
        $iPart = 0.0;
        $oPart = 0.0;
    }

    $item['principal_part'] = $pPart;
    $item['interest_part'] = $iPart;
    $item['op_fee_part'] = $oPart;

    $sumPrincipal += $pPart;
    $sumInterest += $iPart;
    $sumOpFee += $oPart;
    $sumTotalCollected += $amt;
}
unset($item);

// 2. Fetch Unpaid, Partial, or Overdue installments up to the selected date
$stmtUnpaid = $pdo->prepare("
    SELECT
        ls.id AS schedule_id,
        ls.installment_no,
        ls.due_date,
        ls.principal_due,
        ls.interest_due,
        ls.operation_fee_due,
        ls.total_due,
        ls.paid_amount,
        ls.status AS schedule_status,
        l.id AS loan_id,
        l.loan_type,
        c.full_name AS customer_name,
        c.phone
    FROM loan_schedules ls
    JOIN loans l ON ls.loan_id = l.id
    JOIN customers c ON l.customer_id = c.id
    WHERE l.co_id = :co_id
      AND l.status != 'completed'
      AND ls.status != 'paid'
      AND ls.due_date <= :selected_date
    ORDER BY ls.due_date ASC, ls.installment_no ASC
");
$stmtUnpaid->execute([
    'co_id' => $coId,
    'selected_date' => $selectedDate,
]);
$unpaidList = $stmtUnpaid->fetchAll();

$totalUnpaidShortfall = 0.0;
foreach ($unpaidList as $u) {
    $totalUnpaidShortfall += max(0, (float) $u['total_due'] - (float) $u['paid_amount']);
}

require_once __DIR__ . '/../includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-4">
    <h3 class="mb-0">Daily Collection &amp; Unpaid Report</h3>
    <a href="<?= BASE_URL ?>/co/dashboard.php" class="btn btn-secondary btn-sm">Back to Dashboard</a>
</div>

<div class="card shadow-sm mb-4">
    <div class="card-body">
        <form method="GET" class="row g-3 align-items-end">
            <div class="col-md-4">
                <label class="form-label">Select Date</label>
                <input type="date" name="date" class="form-control" value="<?= e($selectedDate) ?>">
            </div>
            <div class="col-md-3">
                <button type="submit" class="btn btn-primary w-100">Filter Report</button>
            </div>
        </form>
    </div>
</div>

<!-- Summary Cards for Selected Date -->
<h5 class="mb-3">1. Collection Breakdown (<?= e($selectedDate) ?>)</h5>
<div class="row g-3 mb-4">
    <div class="col-md-3">
        <div class="card border-primary shadow-sm">
            <div class="card-body">
                <div class="text-muted small">Principal Collected</div>
                <div class="fs-5 fw-bold text-primary"><?= number_format($sumPrincipal, 2) ?></div>
            </div>
        </div>
    </div>
    <div class="col-md-3">
        <div class="card border-info shadow-sm">
            <div class="card-body">
                <div class="text-muted small">Interest Collected</div>
                <div class="fs-5 fw-bold text-info"><?= number_format($sumInterest, 2) ?></div>
            </div>
        </div>
    </div>
    <div class="col-md-3">
        <div class="card border-warning shadow-sm">
            <div class="card-body">
                <div class="text-muted small">Operation Fee Collected</div>
                <div class="fs-5 fw-bold text-warning"><?= number_format($sumOpFee, 2) ?></div>
            </div>
        </div>
    </div>
    <div class="col-md-3">
        <div class="card border-success shadow-sm">
            <div class="card-body">
                <div class="text-muted small">Total Collected</div>
                <div class="fs-5 fw-bold text-success"><?= number_format($sumTotalCollected, 2) ?></div>
            </div>
        </div>
    </div>
</div>

<!-- Paid Customers List -->
<div class="card shadow-sm mb-5">
    <div class="card-header bg-success text-white">
        Collected Payments List (<?= count($collectedList) ?> Transactions)
    </div>
    <div class="card-body table-responsive">
        <table class="table table-bordered table-hover align-middle mb-0">
            <thead class="table-light">
                <tr>
                    <th>#</th>
                    <th>Customer Name</th>
                    <th>Loan Type</th>
                    <th>Principal</th>
                    <th>Interest</th>
                    <th>Operation Fee</th>
                    <th>Total Paid</th>
                    <th>Status</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($collectedList)): ?>
                    <tr>
                        <td colspan="8" class="text-center text-muted">No payments collected on this date.</td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($collectedList as $idx => $col): ?>
                        <tr>
                            <td><?= $idx + 1 ?></td>
                            <td><?= e($col['customer_name']) ?></td>
                            <td class="text-uppercase"><?= e($col['loan_type']) ?></td>
                            <td><?= number_format($col['principal_part'], 2) ?></td>
                            <td><?= number_format($col['interest_part'], 2) ?></td>
                            <td><?= number_format($col['op_fee_part'], 2) ?></td>
                            <td class="fw-bold text-success"><?= number_format((float) $col['amount_collected'], 2) ?></td>
                            <td>
                                <?php if ($col['collection_status'] === 'verified'): ?>
                                    <span class="badge bg-success">Verified</span>
                                <?php else: ?>
                                    <span class="badge bg-warning text-dark">Pending</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- Unpaid / Partial / Overdue Customers List -->
<div class="d-flex justify-content-between align-items-center mb-3">
    <h5 class="mb-0 text-danger">2. Unpaid / Partial / Overdue Due Up To <?= e($selectedDate) ?></h5>
    <span class="badge bg-danger fs-6">Total Unpaid / Shortfall: <?= number_format($totalUnpaidShortfall, 2) ?></span>
</div>

<div class="card shadow-sm">
    <div class="card-body table-responsive">
        <table class="table table-bordered table-hover align-middle mb-0">
            <thead class="table-light">
                <tr>
                    <th>#</th>
                    <th>Customer Name</th>
                    <th>Phone</th>
                    <th>Installment #</th>
                    <th>Due Date</th>
                    <th>Amount Due</th>
                    <th>Paid So Far</th>
                    <th>Remaining Due</th>
                    <th>Status</th>
                    <th>Action</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($unpaidList)): ?>
                    <tr>
                        <td colspan="10" class="text-center text-success fw-bold">All due installments up to this date have been fully paid!</td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($unpaidList as $idx => $u): ?>
                        <?php
                        $dueAmt = (float) $u['total_due'];
                        $paidAmt = (float) $u['paid_amount'];
                        $remDue = max(0, $dueAmt - $paidAmt);
                        $isOverdue = ($u['due_date'] < $selectedDate);
                        ?>
                        <tr>
                            <td><?= $idx + 1 ?></td>
                            <td class="fw-bold"><?= e($u['customer_name']) ?></td>
                            <td><?= e($u['phone'] ?? '-') ?></td>
                            <td>#<?= (int) $u['installment_no'] ?> (<?= strtoupper(e($u['loan_type'])) ?>)</td>
                            <td><?= e($u['due_date']) ?></td>
                            <td><?= number_format($dueAmt, 2) ?></td>
                            <td class="text-success"><?= number_format($paidAmt, 2) ?></td>
                            <td class="fw-bold text-danger"><?= number_format($remDue, 2) ?></td>
                            <td>
                                <?php if ($u['schedule_status'] === 'partial'): ?>
                                    <span class="badge bg-info text-dark">Partial <?= $isOverdue ? '(Late)' : '' ?></span>
                                <?php elseif ($isOverdue): ?>
                                    <span class="badge bg-danger">Overdue / Late</span>
                                <?php else: ?>
                                    <span class="badge bg-warning text-dark">Unpaid Today</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <a href="<?= BASE_URL ?>/co/collect_payment.php?loan_id=<?= (int) $u['loan_id'] ?>" class="btn btn-success btn-sm">
                                    Collect Now
                                </a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>