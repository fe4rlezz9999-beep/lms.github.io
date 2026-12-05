<?php
require_once __DIR__ . '/../includes/auth_check.php';
require_role(['CO']);
require_once __DIR__ . '/../config/db.php';

$coId = (int) $_SESSION['user_id'];
$error = '';
$success = '';

$loanConfig = [
    'day' => [
        'label' => 'Day',
        'min_amount' => 400000,
        'max_amount' => 8000000,
        'min_period' => 20,
        'max_period' => 60,
        'period_unit' => 'Days',
        'interest_rate' => 0.05,
        'operation_rate' => 0.2,
        'admin_rate' => 4.0,
    ],
    'week' => [
        'label' => 'Week',
        'min_amount' => 400000,
        'max_amount' => 8000000,
        'min_period' => 6,
        'max_period' => 32,
        'period_unit' => 'Weeks',
        'interest_rate' => 0.35,
        'operation_rate' => 1.5,
        'admin_rate' => 4.0,
    ],
    'half_month' => [
        'label' => 'Half Month',
        'min_amount' => 400000,
        'max_amount' => 8000000,
        'min_period' => 6,
        'max_period' => 32,
        'period_unit' => 'Times',
        'interest_rate' => 0.7,
        'operation_rate' => 3.0,
        'admin_rate' => 4.0,
    ],
    'month' => [
        'label' => 'Month',
        'min_amount' => 400000,
        'max_amount' => 40000000,
        'min_period' => 1,
        'max_period' => 36,
        'period_unit' => 'Months',
        'interest_rate' => 1.5,
        'operation_rate' => 3.5,
        'admin_rate' => 4.0,
    ],
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $fullName = trim($_POST['full_name'] ?? '');
    $nationalId = trim($_POST['national_id'] ?? '');
    $address = trim($_POST['address'] ?? '');
    $phone = trim($_POST['phone'] ?? '');
    $loanType = $_POST['loan_type'] ?? 'day';
    $loanAmount = (float) ($_POST['loan_amount'] ?? 0);
    $durationValue = (int) ($_POST['duration_value'] ?? 0);
    $firstDueDate = trim($_POST['next_due_date'] ?? '');

    if (!isset($loanConfig[$loanType])) {
        $error = 'Invalid loan type selected.';
    } else {
        $cfg = $loanConfig[$loanType];

        if ($loanType === 'month') {
            $operationRate = (float) ($_POST['operation_rate'] ?? $cfg['operation_rate']);
            if ($operationRate < 3.5 || $operationRate > 6.0) {
                $error = 'For Monthly loan, operation service rate must be between 3.5% and 6%.';
            }
        } else {
            $operationRate = $cfg['operation_rate'];
        }

        $interestRate = $cfg['interest_rate'];
        $adminRate = $cfg['admin_rate'];

        if ($error === '') {
            if (
                $fullName === '' ||
                $nationalId === '' ||
                $address === '' ||
                $firstDueDate === '' ||
                $loanAmount < $cfg['min_amount'] ||
                $loanAmount > $cfg['max_amount'] ||
                $durationValue < $cfg['min_period'] ||
                $durationValue > $cfg['max_period']
            ) {
                $error = sprintf(
                    'Please check inputs: Amount for %s must be %s - %s KHR, and period must be %d - %d %s.',
                    $cfg['label'],
                    number_format($cfg['min_amount']),
                    number_format($cfg['max_amount']),
                    $cfg['min_period'],
                    $cfg['max_period'],
                    strtolower($cfg['period_unit'])
                );
            }
        }
    }

    if ($error === '') {
        try {
            $pdo->beginTransaction();

            $stmtCust = $pdo->prepare('
                INSERT INTO customers (co_id, full_name, national_id, address, phone)
                VALUES (:co_id, :full_name, :national_id, :address, :phone)
            ');
            $stmtCust->execute([
                'co_id' => $coId,
                'full_name' => $fullName,
                'national_id' => $nationalId,
                'address' => $address,
                'phone' => $phone !== '' ? $phone : null,
            ]);
            $customerId = (int) $pdo->lastInsertId();

            $adminFeeAmount = round($loanAmount * ($adminRate / 100), 2);
            $totalInterestAmount = round(($loanAmount * ($interestRate / 100)) * $durationValue, 2);
            $totalOperationFee = round(($loanAmount * ($operationRate / 100)) * $durationValue, 2);
            $totalPayable = round($loanAmount + $totalInterestAmount + $totalOperationFee, 2);
            $installmentAmount = round($totalPayable / $durationValue, 2);
            $durationMonthsEquivalent = ($loanType === 'month') ? $durationValue : max(1, (int) ceil($durationValue / 30));

            $stmtLoan = $pdo->prepare("
                INSERT INTO loans (
                    customer_id, co_id, loan_type, loan_amount, interest_rate,
                    interest_rate_per_period, operation_fee_rate, admin_fee_rate,
                    admin_fee_amount, operation_fee_amount, total_interest_amount,
                    installment_amount, duration_months, duration_value,
                    total_payable, remaining_balance, next_due_date, status
                ) VALUES (
                    :customer_id, :co_id, :loan_type, :loan_amount, :interest_rate,
                    :interest_rate_per_period, :operation_fee_rate, :admin_fee_rate,
                    :admin_fee_amount, :operation_fee_amount, :total_interest_amount,
                    :installment_amount, :duration_months, :duration_value,
                    :total_payable, :remaining_balance, :next_due_date, 'active'
                )
            ");
            $stmtLoan->execute([
                'customer_id' => $customerId,
                'co_id' => $coId,
                'loan_type' => $loanType,
                'loan_amount' => $loanAmount,
                'interest_rate' => $interestRate,
                'interest_rate_per_period' => $interestRate,
                'operation_fee_rate' => $operationRate,
                'admin_fee_rate' => $adminRate,
                'admin_fee_amount' => $adminFeeAmount,
                'operation_fee_amount' => $totalOperationFee,
                'total_interest_amount' => $totalInterestAmount,
                'installment_amount' => $installmentAmount,
                'duration_months' => $durationMonthsEquivalent,
                'duration_value' => $durationValue,
                'total_payable' => $totalPayable,
                'remaining_balance' => $totalPayable,
                'next_due_date' => $firstDueDate,
            ]);
            $loanId = (int) $pdo->lastInsertId();

            $principalPerPeriod = round($loanAmount / $durationValue, 2);
            $interestPerPeriod = round($totalInterestAmount / $durationValue, 2);
            $opFeePerPeriod = round($totalOperationFee / $durationValue, 2);

            $sumPrincipal = 0.0;
            $sumInterest = 0.0;
            $sumOpFee = 0.0;

            $stmtSched = $pdo->prepare("
                INSERT INTO loan_schedules (
                    loan_id, installment_no, due_date,
                    principal_due, interest_due, operation_fee_due, total_due
                ) VALUES (
                    :loan_id, :installment_no, :due_date,
                    :principal_due, :interest_due, :operation_fee_due, :total_due
                )
            ");

            for ($i = 1; $i <= $durationValue; $i++) {
                if ($i === 1) {
                    $dueDate = $firstDueDate;
                } else {
                    $offset = $i - 1;
                    $modifier = match ($loanType) {
                        'day' => "+{$offset} days",
                        'week' => '+' . ($offset * 7) . ' days',
                        'half_month' => '+' . ($offset * 15) . ' days',
                        'month' => "+{$offset} months",
                    };
                    $dueDate = date('Y-m-d', strtotime($firstDueDate . ' ' . $modifier));
                }

                if ($i < $durationValue) {
                    $pDue = $principalPerPeriod;
                    $iDue = $interestPerPeriod;
                    $oDue = $opFeePerPeriod;
                    $sumPrincipal += $pDue;
                    $sumInterest += $iDue;
                    $sumOpFee += $oDue;
                } else {
                    $pDue = round($loanAmount - $sumPrincipal, 2);
                    $iDue = round($totalInterestAmount - $sumInterest, 2);
                    $oDue = round($totalOperationFee - $sumOpFee, 2);
                }

                $tDue = round($pDue + $iDue + $oDue, 2);

                $stmtSched->execute([
                    'loan_id' => $loanId,
                    'installment_no' => $i,
                    'due_date' => $dueDate,
                    'principal_due' => $pDue,
                    'interest_due' => $iDue,
                    'operation_fee_due' => $oDue,
                    'total_due' => $tDue,
                ]);
            }

            $pdo->commit();
            $success = 'Customer, loan, and repayment schedule created successfully!';
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $error = 'Error saving data: ' . $e->getMessage();
        }
    }
}

require_once __DIR__ . '/../includes/header.php';
?>

<h3 class="mb-4">Add New Customer &amp; Loan</h3>

<?php if ($error !== ''): ?>
    <div class="alert alert-danger"><?= e($error) ?></div>
<?php endif; ?>
<?php if ($success !== ''): ?>
    <div class="alert alert-success"><?= e($success) ?></div>
<?php endif; ?>

<div class="card shadow-sm">
    <div class="card-body">
        <form method="POST" id="loanForm">
            <div class="row g-3">
                <div class="col-md-6">
                    <label class="form-label">Customer Full Name *</label>
                    <input type="text" name="full_name" class="form-control" required placeholder="Example: Sok Vanna">
                </div>
                <div class="col-md-6">
                    <label class="form-label">National ID *</label>
                    <input type="text" name="national_id" class="form-control" required placeholder="Example: 012345678">
                </div>
                <div class="col-md-8">
                    <label class="form-label">Address *</label>
                    <input type="text" name="address" class="form-control" required placeholder="Village / Commune / District / Province">
                </div>
                <div class="col-md-4">
                    <label class="form-label">Phone Number</label>
                    <input type="text" name="phone" class="form-control" placeholder="012 345 678">
                </div>

                <div class="col-md-4">
                    <label class="form-label">Loan Type *</label>
                    <select name="loan_type" id="loan_type" class="form-select" required>
                        <option value="day">Day</option>
                        <option value="week">Week</option>
                        <option value="half_month">Half Month</option>
                        <option value="month">Month</option>
                    </select>
                </div>

                <div class="col-md-4">
                    <label class="form-label">Loan Amount (KHR) *</label>
                    <input type="number" step="1000" name="loan_amount" id="loan_amount" class="form-control" required value="1000000">
                    <div class="form-text" id="amount_hint">Allowed: 400,000 - 8,000,000 KHR</div>
                </div>

                <div class="col-md-4">
                    <label class="form-label" id="period_label">Loan Period (Days) *</label>
                    <input type="number" name="duration_value" id="duration_value" class="form-control" required value="30">
                    <div class="form-text" id="period_hint">Allowed: 20 - 60 days</div>
                </div>

                <div class="col-md-3">
                    <label class="form-label">Interest Rate / Period (%)</label>
                    <input type="number" step="0.01" name="interest_rate" id="interest_rate" class="form-control bg-light" readonly value="0.05">
                </div>

                <div class="col-md-3">
                    <label class="form-label">Operation Fee Rate (%)</label>
                    <input type="number" step="0.01" name="operation_rate" id="operation_rate" class="form-control bg-light" readonly value="0.2">
                    <div class="form-text" id="operation_hint">Fixed by loan type</div>
                </div>

                <div class="col-md-3">
                    <label class="form-label">Admin Fee Rate (%)</label>
                    <input type="number" step="0.01" name="admin_fee" id="admin_fee" class="form-control bg-light" readonly value="4.0">
                    <div class="form-text">Fixed 4% for all loans</div>
                </div>

                <div class="col-md-3">
                    <label class="form-label">First Due Date *</label>
                    <input type="date" name="next_due_date" class="form-control" required value="<?= date('Y-m-d', strtotime('+1 day')) ?>">
                </div>
            </div>

            <div class="mt-4">
                <button type="submit" class="btn btn-primary">Save Customer &amp; Loan</button>
                <a href="<?= BASE_URL ?>/co/dashboard.php" class="btn btn-secondary">Back</a>
            </div>
        </form>
    </div>
</div>

<script>
const loanRules = {
    day: {
        minAmt: 400000,
        maxAmt: 8000000,
        minPer: 20,
        maxPer: 60,
        unit: 'Days',
        unitLower: 'days',
        interest: 0.05,
        operation: 0.2,
        editableOp: false,
        defaultPer: 30
    },
    week: {
        minAmt: 400000,
        maxAmt: 8000000,
        minPer: 6,
        maxPer: 32,
        unit: 'Weeks',
        unitLower: 'weeks',
        interest: 0.35,
        operation: 1.5,
        editableOp: false,
        defaultPer: 12
    },
    half_month: {
        minAmt: 400000,
        maxAmt: 8000000,
        minPer: 6,
        maxPer: 32,
        unit: 'Times',
        unitLower: 'times',
        interest: 0.7,
        operation: 3.0,
        editableOp: false,
        defaultPer: 12
    },
    month: {
        minAmt: 400000,
        maxAmt: 40000000,
        minPer: 1,
        maxPer: 36,
        unit: 'Months',
        unitLower: 'months',
        interest: 1.5,
        operation: 3.5,
        editableOp: true,
        defaultPer: 12
    }
};

const loanTypeEl = document.getElementById('loan_type');
const amountEl = document.getElementById('loan_amount');
const periodEl = document.getElementById('duration_value');
const interestEl = document.getElementById('interest_rate');
const operationEl = document.getElementById('operation_rate');
const amountHintEl = document.getElementById('amount_hint');
const periodLabelEl = document.getElementById('period_label');
const periodHintEl = document.getElementById('period_hint');
const operationHintEl = document.getElementById('operation_hint');

function applyLoanTypeRules() {
    const type = loanTypeEl.value;
    const rule = loanRules[type];
    if (!rule) return;

    amountEl.min = rule.minAmt;
    amountEl.max = rule.maxAmt;
    amountHintEl.textContent = `Allowed: ${rule.minAmt.toLocaleString()} - ${rule.maxAmt.toLocaleString()} KHR`;

    periodEl.min = rule.minPer;
    periodEl.max = rule.maxPer;
    periodEl.value = rule.defaultPer;
    periodLabelEl.textContent = `Loan Period (${rule.unit}) *`;
    periodHintEl.textContent = `Allowed: ${rule.minPer} - ${rule.maxPer} ${rule.unitLower}`;

    interestEl.value = rule.interest;
    operationEl.value = rule.operation;

    if (rule.editableOp) {
        operationEl.readOnly = false;
        operationEl.classList.remove('bg-light');
        operationEl.min = 3.5;
        operationEl.max = 6.0;
        operationHintEl.textContent = 'Allowed: 3.5% - 6% for Month';
    } else {
        operationEl.readOnly = true;
        operationEl.classList.add('bg-light');
        operationEl.removeAttribute('min');
        operationEl.removeAttribute('max');
        operationHintEl.textContent = 'Fixed by loan type';
    }
}

loanTypeEl.addEventListener('change', applyLoanTypeRules);
applyLoanTypeRules();
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>