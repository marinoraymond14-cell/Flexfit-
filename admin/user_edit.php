<?php
declare(strict_types=1);

// Purpose: Admin account update page (username/email/role and optional password reset).

require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/layout.php';

// This page is restricted to admins.
require_admin();

$id = to_int($_GET['id'] ?? 0);
if ($id <= 0) {
    set_flash('error', 'Invalid account ID.');
    redirect('admin/users.php');
}

$approvalEnabled = has_account_approval_status($pdo);
$accountSql = $approvalEnabled
    ? 'SELECT id, username, email, role, approval_status, created_at FROM accounts WHERE id = :id LIMIT 1'
    : 'SELECT id, username, email, role, created_at FROM accounts WHERE id = :id LIMIT 1';
$stmt = $pdo->prepare($accountSql);
$stmt->execute(['id' => $id]);
$account = $stmt->fetch();

if (!$account) {
    set_flash('error', 'Account not found.');
    redirect('admin/users.php');
}

$currentAdmin = current_user();
$isEditingSelf = $currentAdmin && (int) $currentAdmin['id'] === (int) $account['id'];
$isAdmin = ((string) $account['role']) === 'admin';

if (is_post()) {
    verify_csrf();

    $username = sanitize_input($_POST['username'] ?? '');
    $email = strtolower(sanitize_input($_POST['email'] ?? ''));
    $role = sanitize_input($_POST['role'] ?? '');
    $approvalStatus = sanitize_input($_POST['approval_status'] ?? 'approved');
    $newPassword = (string) ($_POST['new_password'] ?? '');

    set_old([
        'username' => $username,
        'email' => $email,
        'role' => $role,
        'approval_status' => $approvalStatus,
    ]);

    $errors = [];

    if ($username === '' || !preg_match('/^[A-Za-z0-9_]{3,30}$/', $username)) {
        $errors[] = 'Username must be 3-30 characters and contain only letters, numbers, and underscores.';
    }

    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errors[] = 'A valid email address is required.';
    }

    if (!in_array($role, ['admin', 'user'], true)) {
        $errors[] = 'Invalid role selected.';
    }

    if ($isEditingSelf && $role !== 'admin') {
        $errors[] = 'You cannot remove your own admin role.';
    }

    if ($approvalEnabled && !in_array($approvalStatus, ['pending', 'approved'], true)) {
        $errors[] = 'Invalid approval status selected.';
    }

    if ($approvalEnabled && $isEditingSelf && $approvalStatus !== 'approved') {
        $errors[] = 'You cannot set your own account to pending.';
    }

    if ($newPassword !== '' && strlen($newPassword) < 8) {
        $errors[] = 'New password must be at least 8 characters.';
    }

    if ($newPassword !== '' && !preg_match('/[A-Z]/', $newPassword)) {
        $errors[] = 'New password must contain at least one uppercase letter.';
    }

    if ($newPassword !== '' && !preg_match('/[0-9]/', $newPassword)) {
        $errors[] = 'New password must contain at least one number.';
    }

    if (!$errors) {
        $duplicateStmt = $pdo->prepare(
            'SELECT id, username, email
             FROM accounts
             WHERE id <> :id AND (username = :username OR email = :email)
             LIMIT 1'
        );
        $duplicateStmt->execute([
            'id' => $id,
            'username' => $username,
            'email' => $email,
        ]);
        $duplicate = $duplicateStmt->fetch();

        if ($duplicate) {
            if (($duplicate['username'] ?? '') === $username) {
                $errors[] = 'Username already exists.';
            }
            if (($duplicate['email'] ?? '') === $email) {
                $errors[] = 'Email already exists.';
            }
        }
    }

    if ($errors) {
        set_flash('error', implode(' ', $errors));
        redirect('admin/user_edit.php?id=' . $id);
    }

    $sql = 'UPDATE accounts SET username = :username, email = :email, role = :role';
    $params = [
        'username' => $username,
        'email' => $email,
        'role' => $role,
        'id' => $id,
    ];

    if ($approvalEnabled) {
        $sql .= ', approval_status = :approval_status';
        $params['approval_status'] = $approvalStatus;
    }

    if ($newPassword !== '') {
        $sql .= ', password = :password';
        $params['password'] = password_hash($newPassword, PASSWORD_DEFAULT);
    }

    $sql .= ' WHERE id = :id';

    $updateStmt = $pdo->prepare($sql);
    $updateStmt->execute($params);

    if ($isEditingSelf && current_user()) {
        $_SESSION['user']['username'] = $username;
        $_SESSION['user']['role'] = $role;
    }

    clear_old();
    set_flash('success', 'Account updated successfully.');
    redirect('admin/users.php');
}

render_header('Manage Account', 'admin/users.php');
?>
<section class="card form-card">
    <h3>Manage Account #<?= e((string) $account['id']) ?></h3>
    <p class="muted">Created: <?= e((string) $account['created_at']) ?></p>
    <form method="post" action="<?= e(url('admin/user_edit.php?id=' . $id)) ?>" novalidate>
        <?= csrf_field() ?>
        <label for="username">Username</label>
        <input type="text" id="username" name="username" value="<?= old('username', (string) $account['username']) ?>" maxlength="30" required>

        <label for="email">Email</label>
        <input type="email" id="email" name="email" value="<?= old('email', (string) ($account['email'] ?? '')) ?>" maxlength="120" required>

        <label for="role">Role</label>
        <?php $selectedRole = old('role', (string) $account['role']); ?>
        <?php if ($isAdmin): ?>
            <input type="hidden" name="role" value="admin">
            <input type="text" id="role" value="Admin" readonly class="locked-input">
        <?php else: ?>
            <input type="hidden" name="role" value="user">
            <input type="text" id="role" value="User" readonly class="locked-input">
        <?php endif; ?>

        <?php if ($approvalEnabled && !$isAdmin): ?>
            <label for="approval_status">Approval Status</label>
            <?php $selectedApproval = old('approval_status', (string) ($account['approval_status'] ?? 'approved')); ?>
            <select id="approval_status" name="approval_status" required>
                <option value="pending" <?= $selectedApproval === 'pending' ? 'selected' : '' ?>>Pending</option>
                <option value="approved" <?= $selectedApproval === 'approved' ? 'selected' : '' ?>>Approved</option>
            </select>
        <?php endif; ?>

        <label for="new_password">New Password (optional)</label>
        <div class="password-wrapper">
            <input type="password" id="new_password" name="new_password" minlength="8" placeholder="Leave blank to keep current password">
            <button type="button" class="toggle-password" onclick="togglePassword('new_password', this)" tabindex="-1" aria-label="Toggle password visibility">
                <svg viewBox="0 0 24 24"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path><circle cx="12" cy="12" r="3"></circle></svg>
            </button>
        </div>

        <div class="form-actions">
            <button type="submit" class="btn btn-primary">Save Changes</button>
            <a class="btn btn-secondary" href="<?= e(url('admin/users.php')) ?>">Back</a>
        </div>
    </form>
</section>
<?php render_footer(); ?>
