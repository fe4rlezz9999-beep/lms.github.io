<?php
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

require_once __DIR__ . '/../includes/auth_check.php';
require_role(['CO']);
require_once __DIR__ . '/../config/db.php';

$coId = (int) ($_SESSION['user_id'] ?? 0);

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
    l.duration_value,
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
$allLoans = $stmt->fetchAll();

$today = date('Y-m-d');

require_once __DIR__ . '/../includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-3">
    <div>
        <h3 class="mb-0">My Assigned Customers (All)</h3>
        <small class="text-muted">All customers and loans assigned to your CO account</small>
    </div>
    <div class="d-flex gap-2">
        <a href="<?= BASE_URL ?>/co/dashboard.php" class="btn btn-secondary btn-sm">Back to Due Today</a>
        <a href="<?= BASE_URL ?>/co/add_customer.php" class="btn btn-primary btn-sm">+ Add New Customer</a>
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
                <?php if (empty($allLoans)): ?>
                    <tr><td colspan="11" class="text-center text-muted">No customers assigned yet.</td></tr>
                <?php else: ?>
                    <?php foreach ($allLoans as $index => $row): ?>
                        <?php
                        $dueDate        = $row['next_due_date'] ?? '';
                        $rawStatus      = strtolower(trim((string) ($row['status'] ?? 'normal')));
                        $remainingVal   = max(0.0, (float) ($row['remaining_balance'] ?? 0));
                        $isPaidOff      = ($rawStatus === 'completed' || $rawStatus === 'paid_off' || $remainingVal <= 0.0001);

                        if ($isPaidOff) {
                            $remainingVal = 0.0;
                        }

                        $isLate = (
                            !$isPaidOff &&
                            ($rawStatus === 'late' || ($dueDate !== '' && $dueDate < $today))
                        );

                        $rawType   = trim((string) ($row['loan_type'] ?? 'General'));
                        $lowerType = strtolower($rawType);
                        $durVal    = (int) (($row['duration_value'] ?? 0) > 0 ? $row['duration_value'] : ($row['duration_months'] ?? 0));

                        if ($lowerType === 'day' || str_contains($lowerType, 'day')) {
                            $loanTypeLabel = 'Day';
                            $durationText  = $durVal . ($durVal === 1 ? ' Day' : ' Days');
                        } elseif ($lowerType === 'week' || str_contains($lowerType, 'week')) {
                            $loanTypeLabel = 'Week';
                            $durationText  = $durVal . ($durVal === 1 ? ' Week' : ' Weeks');
                        } elseif ($lowerType === 'half_month' || str_contains($lowerType, 'half')) {
                            $loanTypeLabel = 'Half Month';
                            $durationText  = $durVal . ($durVal === 1 ? ' Half Month' : ' Half Months');
                        } else {
                            $loanTypeLabel = $rawType !== '' ? ucfirst($rawType) : 'Month';
                            $durationText  = $durVal . ($durVal === 1 ? ' Month' : ' Months');
                        }
                        ?>
                        <tr class="<?= $isPaidOff ? 'table-success bg-opacity-25' : '' ?>">
                            <td><?= $index + 1 ?></td>
                            <td><?= e($row['full_name']) ?></td>
                            <td><?= e($row['national_id']) ?></td>
                            <td><?= e($row['address']) ?></td>
                            <td><span class="badge bg-light text-dark border"><?= e($loanTypeLabel) ?></span></td>
                            <td><?= number_format((float) $row['loan_amount'], 2) ?> KHR</td>
                            <td><?= e($durationText) ?></td>
                            <td class="fw-bold <?= $isPaidOff ? 'text-success' : '' ?>">
                                <?= number_format($remainingVal, 2) ?> KHR
                            </td>
                            <td>
                                <?php if ($isPaidOff): ?>
                                    <span class="text-muted">-</span>
                                <?php else: ?>
                                    <?= e($dueDate) ?>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if ($isPaidOff): ?>
                                    <span class="badge bg-success">Paid Off</span>
                                <?php elseif ($isLate): ?>
                                    <span class="badge bg-danger">Late</span>
                                <?php else: ?>
                                    <span class="badge bg-primary">Normal</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <div class="d-flex flex-wrap align-items-center gap-1">
                                    <?php if ($isPaidOff): ?>
                                        <span class="badge bg-success-subtle text-success border border-success">
                                            &#10003; Paid Off
                                        </span>
                                    <?php elseif ($remainingVal > 0): ?>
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