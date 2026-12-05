<?php
require_once __DIR__ . '/../includes/auth_check.php';
require_role(['CS']);
require_once __DIR__ . '/../config/db.php';

$cashierId = (int) $_SESSION['user_id'];
$error = '';
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $coId = (int) ($_POST['co_id'] ?? 0);
    $actualCashReceived = (float) ($_POST['actual_cash_received'] ?? 0);

    if ($coId <= 0 || $actualCashReceived <= 0) {
        $error = 'Please select a CO and enter the actual cash amount received.';
    } else {
        try {
            $pdo->beginTransaction();

            // Fetch pending collections collected today by this CO
            $stmtPending = $pdo->prepare("
                SELECT id, amount_collected
                FROM collections
                WHERE co_id = :co_id
                  AND collection_date = CURDATE()
                  AND status IN ('pending', 'pending_verify')
                FOR UPDATE
            ");
            $stmtPending->execute(['co_id' => $coId]);
            $pendingRows = $stmtPending->fetchAll();

            if (empty($pendingRows)) {
                throw new RuntimeException('This CO has no pending collections to settle today.');
            }

            $expectedTotal = 0.0;
            foreach ($pendingRows as $p) {
                $expectedTotal += (float) $p['amount_collected'];
            }
            $expectedTotal = round($expectedTotal, 2);

            // Verify actual cash received against total collected in the system
            if (round($actualCashReceived, 2) !== $expectedTotal) {
                throw new RuntimeException(
                    'Cash amount does not match! CO collected in system: $' . number_format($expectedTotal, 2) .
                    ', but actual cash verified: $' . number_format($actualCashReceived, 2) .
                    '. Please re-check the cash before closing settlement.'
                );
            }

            // Close settlement (update status to verified)
            $stmtVerify = $pdo->prepare("
                UPDATE collections
                SET status = 'verified',
                    verified_by = :verified_by,
                    verified_at = NOW()
                WHERE co_id = :co_id
                  AND collection_date = CURDATE()
                  AND status IN ('pending', 'pending_verify')
            ");
            $stmtVerify->execute([
                'verified_by' => $cashierId,
                'co_id' => $coId,
            ]);

            $pdo->commit();
            $success = 'Verified and closed today\'s collection settlement of $' . number_format($expectedTotal, 2) . ' successfully!';
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $error = $e->getMessage();
        }
    }
}

// Summary by CO for today
$stmtByCo = $pdo->query("
    SELECT
        u.id AS co_id,
        u.full_name AS co_name,
        COALESCE(SUM(CASE WHEN col.status IN ('pending', 'pending_verify') THEN col.amount_collected ELSE 0 END), 0) AS pending_amount,
        COALESCE(SUM(CASE WHEN col.status = 'verified' THEN col.amount_collected ELSE 0 END), 0) AS verified_amount,
        COUNT(CASE WHEN col.status IN ('pending', 'pending_verify') THEN 1 END) AS pending_count
    FROM users u
    LEFT JOIN collections col ON u.id = col.co_id AND col.collection_date = CURDATE()
    WHERE u.role = 'CO'
    GROUP BY u.id, u.full_name
    ORDER BY u.full_name ASC
");
$coSummaries = $stmtByCo->fetchAll();

require_once __DIR__ . '/../includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-4">
    <h3 class="mb-0">Cash Verification &amp; Daily Settlement with CO</h3>
    <a href="<?= BASE_URL ?>/cashier/dashboard.php" class="btn btn-secondary btn-sm">&larr; Back to Dashboard</a>
</div>

<?php if ($error !== ''): ?>
    <div class="alert alert-danger"><?= e($error) ?></div>
<?php endif; ?>
<?php if ($success !== ''): ?>
    <div class="alert alert-success"><?= e($success) ?></div>
<?php endif; ?>

<div class="row g-4">
    <div class="col-md-5">
        <div class="card shadow-sm">
            <div class="card-header bg-primary text-white">Verification &amp; Settlement Form</div>
            <div class="card-body">
                <form method="POST">
                    <div class="mb-3">
                        <label class="form-label">Select Credit Officer (CO) *</label>
                        <select name="co_id" id="coSelect" class="form-select" required>
                            <option value="" data-pending="0">-- Select CO --</option>
                            <?php foreach ($coSummaries as $cs): ?>
                                <?php $pendingVal = (float) ($cs['pending_amount'] ?? 0); ?>
                                <option value="<?= (int) $cs['co_id'] ?>" data-pending="<?= htmlspecialchars((string) $pendingVal, ENT_QUOTES, 'UTF-8') ?>">
                                    <?= e($cs['co_name']) ?> (Pending Settlement: <?= number_format($pendingVal, 2) ?> KHR)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Actual Cash Received (KHR) *</label>

                        <input type="number" step="0.01" min="0.01" name="actual_cash_received" id="actualCashInput" class="form-control" required placeholder="0.00">
                        <div class="form-text">Must match the total pending cash collected by the CO for settlement.</div>
                    </div>
                    <button type="submit" class="btn btn-primary w-100">Verify &amp; Close Settlement</button>
                </form>

            </div>
        </div>
    </div>

    <div class="col-md-7">
        <div class="card shadow-sm">
            <div class="card-header bg-dark text-white">Today's CO Collection Status</div>
            <div class="card-body table-responsive">
                <table class="table table-bordered align-middle">
                    <thead class="table-light">
                        <tr>
                            <th>CO</th>
                            <th>Pending Settlement</th>
                            <th>Settled / Verified</th>
                            <th>Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($coSummaries as $cs): ?>
                            <tr>
                                <td><?= e($cs['co_name']) ?></td>
                                <td class="fw-bold text-warning"><?= number_format((float) $cs['pending_amount'], 2) ?> KHR</td>
                                <td class="fw-bold text-success"><?= number_format((float) $cs['verified_amount'], 2) ?> KHR</td>
                                <td>
                                    <?php if ((float) $cs['pending_amount'] > 0): ?>
                                        <span class="badge bg-warning text-dark"><?= (int) $cs['pending_count'] ?> Pending Item(s)</span>
                                    <?php elseif ((float) $cs['verified_amount'] > 0): ?>
                                        <span class="badge bg-success">Settled</span>
                                    <?php else: ?>
                                        <span class="badge bg-secondary">No Collections</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>
<script>
document.addEventListener('DOMContentLoaded', function () {
    const coSelect = document.getElementById('coSelect');
    const actualCashInput = document.getElementById('actualCashInput');

    if (!coSelect || !actualCashInput) return;

    coSelect.addEventListener('change', function () {
        const selectedOption = coSelect.options[coSelect.selectedIndex];
        const pendingRaw = selectedOption ? selectedOption.getAttribute('data-pending') : '0';
        const pendingNum = parseFloat(pendingRaw || '0');

        if (coSelect.value === '') {
            actualCashInput.value = '';
        } else {
            actualCashInput.value = pendingNum.toFixed(2);
        }
    });
});
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>