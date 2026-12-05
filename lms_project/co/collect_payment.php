<?php
require_once __DIR__ . '/../includes/auth_check.php';
require_role(['CO']);
require_once __DIR__ . '/../config/db.php';

$coId = (int) $_SESSION['user_id'];
$selectedLoanId = (int) ($_GET['loan_id'] ?? ($_POST['loan_id'] ?? 0));
$today = date('Y-m-d');
$error = '';
$success = '';

// Load active/unpaid loans assigned to this CO
$stmtLoans = $pdo->prepare("
    SELECT
        l.id AS loan_id,
        l.loan_type,
        l.loan_amount,
        l.duration_value,
        l.total_payable,
        l.remaining_balance,
        l.next_due_date,
        l.status,
        c.full_name AS customer_name,
        c.national_id
    FROM loans l
    JOIN customers c ON l.customer_id = c.id
    WHERE l.co_id = :co_id
      AND l.status != 'completed'
      AND l.remaining_balance > 0
    ORDER BY c.full_name ASC, l.id DESC
");
$stmtLoans->execute(['co_id' => $coId]);
$loans = $stmtLoans->fetchAll();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $loanId = (int) ($_POST['loan_id'] ?? 0);
    $amountCollected = (float) ($_POST['amount_collected'] ?? 0);
    $selectedLoanId = $loanId;

    if ($loanId <= 0 || $amountCollected <= 0) {
        $error = 'Please select a customer loan and enter a valid amount greater than 0.';
    } else {
        try {
            $pdo->beginTransaction();

            $stmtCheck = $pdo->prepare("
                SELECT id, remaining_balance, status
                FROM loans
                WHERE id = :loan_id AND co_id = :co_id
                FOR UPDATE
            ");
            $stmtCheck->execute([
                'loan_id' => $loanId,
                'co_id' => $coId,
            ]);
            $loanRow = $stmtCheck->fetch();

            if (!$loanRow) {
                throw new RuntimeException('Loan not found or not assigned to you.');
            }

            $currentRemaining = (float) $loanRow['remaining_balance'];
            if ($amountCollected > $currentRemaining + 0.01) {
                throw new RuntimeException('Collected amount cannot exceed remaining balance (' . number_format($currentRemaining, 2) . ').');
            }

            // 1. Insert collection record
            $stmtCol = $pdo->prepare("
                INSERT INTO collections (loan_id, co_id, collection_date, amount_collected, status)
                VALUES (:loan_id, :co_id, :collection_date, :amount_collected, 'pending')
            ");
            $stmtCol->execute([
                'loan_id' => $loanId,
                'co_id' => $coId,
                'collection_date' => $today,
                'amount_collected' => $amountCollected,
            ]);

            // 2. Apply payment to loan_schedules (oldest unpaid/partial first)
            $remainingToApply = round($amountCollected, 2);
            $stmtSchedList = $pdo->prepare("
                SELECT id, installment_no, due_date, total_due, paid_amount, status
                FROM loan_schedules
                WHERE loan_id = :loan_id AND status != 'paid'
                ORDER BY installment_no ASC
                FOR UPDATE
            ");
            $stmtSchedList->execute(['loan_id' => $loanId]);
            $pendingSchedules = $stmtSchedList->fetchAll();

            $stmtUpdateSched = $pdo->prepare("
                UPDATE loan_schedules
                SET paid_amount = :paid_amount,
                    status = :status,
                    paid_at = :paid_at
                WHERE id = :id
            ");

            foreach ($pendingSchedules as $sc) {
                if ($remainingToApply <= 0) {
                    break;
                }
                $dueTotal = (float) $sc['total_due'];
                $alreadyPaid = (float) $sc['paid_amount'];
                $needed = round(max(0, $dueTotal - $alreadyPaid), 2);

                if ($needed <= 0) {
                    continue;
                }

                if ($remainingToApply >= $needed) {
                    $newPaid = round($alreadyPaid + $needed, 2);
                    $remainingToApply = round($remainingToApply - $needed, 2);
                    $stmtUpdateSched->execute([
                        'paid_amount' => $newPaid,
                        'status' => 'paid',
                        'paid_at' => date('Y-m-d H:i:s'),
                        'id' => (int) $sc['id'],
                    ]);
                } else {
                    $newPaid = round($alreadyPaid + $remainingToApply, 2);
                    $remainingToApply = 0.0;
                    $stmtUpdateSched->execute([
                        'paid_amount' => $newPaid,
                        'status' => 'partial',
                        'paid_at' => null,
                        'id' => (int) $sc['id'],
                    ]);
                }
            }

            // 3. Update loan remaining balance & next_due_date
            $newBalance = round(max(0, $currentRemaining - $amountCollected), 2);
            $newStatus = ($newBalance <= 0) ? 'completed' : 'active';

            $stmtNextDue = $pdo->prepare("
                SELECT due_date
                FROM loan_schedules
                WHERE loan_id = :loan_id AND status != 'paid'
                ORDER BY installment_no ASC
                LIMIT 1
            ");
            $stmtNextDue->execute(['loan_id' => $loanId]);
            $nextDueRow = $stmtNextDue->fetch();
            $nextDueDate = $nextDueRow ? $nextDueRow['due_date'] : $today;

            $stmtUpdLoan = $pdo->prepare("
                UPDATE loans
                SET remaining_balance = :remaining_balance,
                    next_due_date = :next_due_date,
                    status = :status
                WHERE id = :id
            ");
            $stmtUpdLoan->execute([
                'remaining_balance' => $newBalance,
                'next_due_date' => $nextDueDate,
                'status' => $newStatus,
                'id' => $loanId,
            ]);

            $pdo->commit();
            $success = 'Payment recorded and repayment schedule updated successfully!';

            // Refresh active loans list
            $stmtLoans->execute(['co_id' => $coId]);
            $loans = $stmtLoans->fetchAll();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $error = $e->getMessage();
        }
    }
}

// Find next unpaid/partial installment summary for selected loan
$nextInstallment = null;
if ($selectedLoanId > 0) {
    $stmtNext = $pdo->prepare("
        SELECT
            installment_no,
            due_date,
            principal_due,
            interest_due,
            operation_fee_due,
            total_due,
            paid_amount,
            status
        FROM loan_schedules
        WHERE loan_id = :loan_id AND status != 'paid'
        ORDER BY installment_no ASC
        LIMIT 1
    ");
    $stmtNext->execute(['loan_id' => $selectedLoanId]);
    $nextInstallment = $stmtNext->fetch();
}

// Load today's collections for this CO
$stmtToday = $pdo->prepare("
    SELECT
        col.id,
        col.amount_collected,
        col.status,
        c.full_name AS customer_name
    FROM collections col
    JOIN loans l ON col.loan_id = l.id
    JOIN customers c ON l.customer_id = c.id
    WHERE col.co_id = :co_id AND col.collection_date = :today
    ORDER BY col.id DESC
");
$stmtToday->execute([
    'co_id' => $coId,
    'today' => $today,
]);
$todayCollections = $stmtToday->fetchAll();

$totalCollectedToday = 0.0;
foreach ($todayCollections as $tc) {
    $totalCollectedToday += (float) $tc['amount_collected'];
}

require_once __DIR__ . '/../includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-4">
    <h3 class="mb-0">Collect daily cash and send closing list with Cashier</h3>
    <a href="<?= BASE_URL ?>/co/dashboard.php" class="btn btn-secondary btn-sm">Back to Dashboard</a>
</div>

<?php if ($error !== ''): ?>
    <div class="alert alert-danger"><?= e($error) ?></div>
<?php endif; ?>
<?php if ($success !== ''): ?>
    <div class="alert alert-success"><?= e($success) ?></div>
<?php endif; ?>

<div class="row g-4">
    <div class="col-md-6">
        <div class="card shadow-sm">
            <div class="card-header bg-success text-white">
                Record today's collection
            </div>
            <div class="card-body">
                <form method="POST" id="collectForm">
                    <div class="mb-3">
                        <label class="form-label">Select customer/loan *</label>
                        <select name="loan_id" id="loan_id" class="form-select" required onchange="onLoanChange(this.value)">
                            <option value="">-- Choose --</option>
                            <?php foreach ($loans as $ln): ?>
                                <?php $lid = (int) $ln['loan_id']; ?>
                                <option value="<?= $lid ?>" <?= ($lid === $selectedLoanId) ? 'selected' : '' ?>>
                                    <?= e($ln['customer_name']) ?> (<?= strtoupper(e($ln['loan_type'])) ?> | Rem: <?= number_format((float) $ln['remaining_balance'], 2) ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <?php if ($nextInstallment): ?>
                        <?php
                        $remainingInstallmentDue = max(0, (float) $nextInstallment['total_due'] - (float) $nextInstallment['paid_amount']);
                        ?>
                        <div class="alert alert-light border mb-3">
                            <div class="fw-bold mb-2">
                                Installment #<?= (int) $nextInstallment['installment_no'] ?> Summary
                                <span class="text-muted fw-normal">(Due: <?= e($nextInstallment['due_date']) ?>)</span>
                            </div>
                            <div class="row g-2 small">
                                <div class="col-6">
                                    <span class="text-muted">Principal:</span>
                                    <strong class="float-end"><?= number_format((float) $nextInstallment['principal_due'], 2) ?></strong>
                                </div>
                                <div class="col-6">
                                    <span class="text-muted">Interest:</span>
                                    <strong class="float-end"><?= number_format((float) $nextInstallment['interest_due'], 2) ?></strong>
                                </div>
                                <div class="col-6">
                                    <span class="text-muted">Operation Fee:</span>
                                    <strong class="float-end"><?= number_format((float) $nextInstallment['operation_fee_due'], 2) ?></strong>
                                </div>
                                <div class="col-6">
                                    <span class="text-muted">Total per Time:</span>
                                    <strong class="float-end text-success"><?= number_format((float) $nextInstallment['total_due'], 2) ?></strong>
                                </div>
                            </div>
                            <?php if ((float) $nextInstallment['paid_amount'] > 0): ?>
                                <div class="mt-2 pt-2 border-top small text-info">
                                    Already paid on this installment: <strong><?= number_format((float) $nextInstallment['paid_amount'], 2) ?></strong> |
                                    Remaining this installment: <strong><?= number_format($remainingInstallmentDue, 2) ?></strong>
                                </div>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>

                    <div class="mb-3">
                        <label class="form-label">Money collected today *</label>
                        <input
                            type="number"
                            step="0.01"
                            min="0.01"
                            name="amount_collected"
                            class="form-control"
                            required
                            placeholder="0.00"
                            value="<?= $nextInstallment ? number_format(max(0, (float) $nextInstallment['total_due'] - (float) $nextInstallment['paid_amount']), 2, '.', '') : '' ?>"
                        >
                    </div>

                    <button type="submit" class="btn btn-success w-100">Collect money in (Collect)</button>
                </form>
            </div>
        </div>
    </div>

    <div class="col-md-6">
        <div class="card shadow-sm">
            <div class="card-header bg-dark text-white">
                Cash register collected today (pending / closed with Cashier)
            </div>
            <div class="card-body table-responsive">
                <table class="table table-bordered align-middle mb-0">
                    <thead>
                        <tr>
                            <th>#</th>
                            <th>Customer</th>
                            <th>Amount</th>
                            <th>Closed list status</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($todayCollections)): ?>
                            <tr>
                                <td colspan="4" class="text-center text-muted">No collections recorded today.</td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($todayCollections as $idx => $tc): ?>
                                <tr>
                                    <td><?= $idx + 1 ?></td>
                                    <td><?= e($tc['customer_name']) ?></td>
                                    <td class="fw-bold"><?= number_format((float) $tc['amount_collected'], 2) ?></td>
                                    <td>
                                        <?php if ($tc['status'] === 'verified'): ?>
                                            <span class="badge bg-success">Closed with Cashier</span>
                                        <?php else: ?>
                                            <span class="badge bg-warning text-dark">Wait for the Cashier to close the register.</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                    <tfoot class="table-light">
                        <tr>
                            <th colspan="2" class="text-end">Total collected today:</th>
                            <th colspan="2" class="text-success fw-bold"><?= number_format($totalCollectedToday, 2) ?></th>
                        </tr>
                    </tfoot>
                </table>
            </div>
        </div>
    </div>
</div>

<script>
function onLoanChange(loanId) {
    const url = new URL(window.location.href);
    if (loanId) {
        url.searchParams.set('loan_id', loanId);
    } else {
        url.searchParams.delete('loan_id');
    }
    window.location.href = url.toString();
}
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>