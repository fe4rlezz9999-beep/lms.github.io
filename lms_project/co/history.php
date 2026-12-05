<?php
require_once __DIR__ . '/../includes/auth_check.php';
require_role(['CO']);
require_once __DIR__ . '/../config/db.php';

$coId = (int) $_SESSION['user_id'];

$stmt = $pdo->prepare("
    SELECT
        col.id,
        col.collection_date,
        col.amount_collected,
        col.status,
        col.verified_at,
        c.full_name,
        c.national_id,
        c.address,
        l.loan_amount,
        l.remaining_balance
    FROM collections col
    JOIN loans l ON col.loan_id = l.id
    JOIN customers c ON l.customer_id = c.id
    WHERE col.co_id = :co_id
    ORDER BY col.collection_date DESC, col.id DESC
");
$stmt->execute(['co_id' => $coId]);
$history = $stmt->fetchAll();

require_once __DIR__ . '/../includes/header.php';
?>

<h3 class="mb-4">Customer Payment History</h3>

<div class="card shadow-sm">
    <div class="card-body table-responsive">
        <table class="table table-bordered table-hover align-middle">
            <thead class="table-light">
                <tr>
                    <th>#</th>
                    <th>Collection Date</th>
                    <th>Customer Name</th>
                    <th>National ID</th>
                    <th>Address</th>
                    <th>Amount Paid</th>
                    <th>Remaining Balance</th>
                    <th>Cashier Status</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($history)): ?>
                    <tr><td colspan="8" class="text-center text-muted">No payment history available yet.</td></tr>
                <?php else: ?>
                    <?php foreach ($history as $i => $h): ?>
                        <tr>
                            <td><?= $i + 1 ?></td>
                            <td><?= e($h['collection_date']) ?></td>
                            <td><?= e($h['full_name']) ?></td>
                            <td><?= e($h['national_id']) ?></td>
                            <td><?= e($h['address']) ?></td>
                            <td class="fw-bold text-success">$<?= number_format((float) $h['amount_collected'], 2) ?></td>
                            <td>$<?= number_format((float) $h['remaining_balance'], 2) ?></td>
                            <td>
                                <?php if ($h['status'] === 'verified'): ?>
                                    <span class="badge bg-success">Verified (<?= e($h['verified_at']) ?>)</span>
                                <?php else: ?>
                                    <span class="badge bg-warning text-dark">Pending Verification</span>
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