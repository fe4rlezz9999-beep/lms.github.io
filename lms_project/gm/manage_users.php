<?php
require_once __DIR__ . '/../includes/auth_check.php';
require_role(['GM']);
require_once __DIR__ . '/../config/db.php';

$error = '';
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $fullName = trim($_POST['full_name'] ?? '');
    $username = trim($_POST['username'] ?? '');
    $password = $_POST['password'] ?? '';
    $role = $_POST['role'] ?? '';

    if ($fullName === '' || $username === '' || $password === '' || !in_array($role, ['GM', 'CO', 'CS', 'BD'], true)) {
        $error = 'Please fill in all staff details and select a valid role.';
    } else {
        try {
            $hash = password_hash($password, PASSWORD_DEFAULT);
            $stmt = $pdo->prepare('
                INSERT INTO users (username, password, full_name, role)
                VALUES (:username, :password, :full_name, :role)
            ');
            $stmt->execute([
                'username' => $username,
                'password' => $hash,
                'full_name' => $fullName,
                'role' => $role,
            ]);
            $success = 'New staff account (' . e($role) . ') created successfully!';
        } catch (PDOException $e) {
            if ((int) $e->getCode() === 23000) {
                $error = 'This username already exists in the system.';
            } else {
                $error = 'Error creating account: ' . $e->getMessage();
            }
        }
    }
}

$users = $pdo->query('SELECT id, username, full_name, role, created_at FROM users ORDER BY id ASC')->fetchAll();

require_once __DIR__ . '/../includes/header.php';
?>

<h3 class="mb-4">Manage Staff Accounts &amp; Roles (GM, CO, CS, BD)</h3>

<?php if ($error !== ''): ?>
    <div class="alert alert-danger"><?= e($error) ?></div>
<?php endif; ?>
<?php if ($success !== ''): ?>
    <div class="alert alert-success"><?= e($success) ?></div>
<?php endif; ?>

<div class="row g-4">
    <div class="col-md-4">
        <div class="card shadow-sm">
            <div class="card-header bg-primary text-white">Create New Staff Account</div>
            <div class="card-body">
                <form method="POST">
                    <div class="mb-3">
                        <label class="form-label">Full Name *</label>
                        <input type="text" name="full_name" class="form-control" required placeholder="Example: Vann Thida">
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Username *</label>
                        <input type="text" name="username" class="form-control" required placeholder="Example: co_thida">
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Password *</label>
                        <input type="password" name="password" class="form-control" required placeholder="At least 6 characters">
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Role *</label>
                        <select name="role" class="form-select" required>
                            <option value="">-- Select Role --</option>
                            <option value="CO">Credit Officer (CO)</option>
                            <option value="CS">Cashier (CS)</option>
                            <option value="BD">Bad Debt (BD)</option>
                            <option value="GM">General Manager (GM)</option>
                        </select>
                    </div>
                    <button type="submit" class="btn btn-primary w-100">Create Account</button>
                </form>
            </div>
        </div>
    </div>

    <div class="col-md-8">
        <div class="card shadow-sm">
            <div class="card-header bg-dark text-white">All System Staff Accounts</div>
            <div class="card-body table-responsive">
                <table class="table table-bordered table-hover align-middle">
                    <thead class="table-light">
                        <tr>
                            <th>#</th>
                            <th>Full Name</th>
                            <th>Username</th>
                            <th>Role</th>
                            <th>Created At</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($users as $i => $u): ?>
                            <tr>
                                <td><?= $i + 1 ?></td>
                                <td><?= e($u['full_name']) ?></td>
                                <td><code><?= e($u['username']) ?></code></td>
                                <td><span class="badge bg-secondary"><?= e($u['role']) ?></span></td>
                                <td><?= e($u['created_at']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>