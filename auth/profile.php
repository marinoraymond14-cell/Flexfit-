<?php
declare(strict_types=1);

// Purpose: Authenticated user profile management (username/email update and password change).

require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/layout.php';

require_login();

$sessionUser = current_user();
if (!$sessionUser) {
    set_flash('error', 'Session expired. Please log in again.');
    redirect('auth/login.php');
}

$accountId = (int) $sessionUser['id'];

if (is_post()) {
    verify_csrf();

    $action = sanitize_input($_POST['action'] ?? '');

    if ($action === 'profile') {
        $username = sanitize_input($_POST['username'] ?? '');
        $email = strtolower(sanitize_input($_POST['email'] ?? ''));

        set_old([
            'username' => $username,
            'email' => $email,
        ]);

        $errors = [];

        if ($username === '' || !preg_match('/^[A-Za-z0-9_]{3,30}$/', $username)) {
            $errors[] = 'Username must be 3-30 characters and contain only letters, numbers, and underscores.';
        }

        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'A valid email address is required.';
        }

        if (!$errors) {
            $duplicateStmt = $pdo->prepare(
                'SELECT id, username, email
                 FROM accounts
                 WHERE id <> :id AND (username = :username OR email = :email)
                 LIMIT 1'
            );
            $duplicateStmt->execute([
                'id' => $accountId,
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
            redirect('auth/profile.php');
        }

        $updateStmt = $pdo->prepare(
            'UPDATE accounts SET username = :username, email = :email WHERE id = :id'
        );
        $updateStmt->execute([
            'username' => $username,
            'email' => $email,
            'id' => $accountId,
        ]);

        $_SESSION['user']['username'] = $username;
        clear_old();
        set_flash('success', 'Profile updated successfully.');
        redirect('auth/profile.php');
    }

    if ($action === 'password') {
        $currentPassword = (string) ($_POST['current_password'] ?? '');
        $newPassword = (string) ($_POST['new_password'] ?? '');
        $confirmPassword = (string) ($_POST['confirm_password'] ?? '');

        $errors = [];

        if ($currentPassword === '' || $newPassword === '' || $confirmPassword === '') {
            $errors[] = 'All password fields are required.';
        }

        if (strlen($newPassword) < 8) {
            $errors[] = 'New password must be at least 8 characters.';
        }

        if ($newPassword !== '' && !preg_match('/[A-Z]/', $newPassword)) {
            $errors[] = 'New password must contain at least one uppercase letter.';
        }

        if ($newPassword !== '' && !preg_match('/[0-9]/', $newPassword)) {
            $errors[] = 'New password must contain at least one number.';
        }

        if ($newPassword !== $confirmPassword) {
            $errors[] = 'New password and confirmation do not match.';
        }

        $passwordStmt = $pdo->prepare('SELECT password FROM accounts WHERE id = :id LIMIT 1');
        $passwordStmt->execute(['id' => $accountId]);
        $row = $passwordStmt->fetch();

        if (!$row || !password_verify($currentPassword, (string) $row['password'])) {
            $errors[] = 'Current password is incorrect.';
        }

        if ($errors) {
            set_flash('error', implode(' ', $errors));
            redirect('auth/profile.php');
        }

        $updatePasswordStmt = $pdo->prepare('UPDATE accounts SET password = :password WHERE id = :id');
        $updatePasswordStmt->execute([
            'password' => password_hash($newPassword, PASSWORD_DEFAULT),
            'id' => $accountId,
        ]);

        set_flash('success', 'Password updated successfully.');
        redirect('auth/profile.php');
    }

    set_flash('error', 'Invalid profile action.');
    redirect('auth/profile.php');
}

$accountStmt = $pdo->prepare('SELECT username, email, role, created_at FROM accounts WHERE id = :id LIMIT 1');
$accountStmt->execute(['id' => $accountId]);
$account = $accountStmt->fetch();

if (!$account) {
    logout_user();
    set_flash('error', 'Your account is no longer available.');
    redirect('auth/login.php');
}

render_header('My Profile', 'auth/profile.php');
?>
<div class="split-grid">
    <section class="card">
        <h3>Profile Information</h3>
        <p class="muted">Role: <?= e(strtoupper((string) $account['role'])) ?> | Joined: <?= e((string) $account['created_at']) ?></p>
        <form method="post" action="<?= e(url('auth/profile.php')) ?>" novalidate>
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="profile">

            <label for="username">Username</label>
            <input type="text" id="username" name="username" value="<?= old('username', (string) $account['username']) ?>" maxlength="30" required>

            <label for="email">Email</label>
            <input type="email" id="email" name="email" value="<?= old('email', (string) ($account['email'] ?? '')) ?>" maxlength="120" required>

            <div class="form-actions">
                <button type="submit" class="btn btn-primary">Update Profile</button>
            </div>
        </form>
    </section>

    <section class="card">
        <h3>Change Password</h3>
        <form method="post" action="<?= e(url('auth/profile.php')) ?>" novalidate>
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="password">

            <label for="current_password">Current Password</label>
            <div class="password-wrapper">
                <input type="password" id="current_password" name="current_password" required>
                <button type="button" class="toggle-password" onclick="togglePassword('current_password', this)" tabindex="-1" aria-label="Toggle password visibility">
                    <svg viewBox="0 0 24 24"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path><circle cx="12" cy="12" r="3"></circle></svg>
                </button>
            </div>

            <label for="new_password">New Password</label>
            <div class="password-wrapper">
                <input type="password" id="new_password" name="new_password" minlength="8" required>
                <button type="button" class="toggle-password" onclick="togglePassword('new_password', this)" tabindex="-1" aria-label="Toggle password visibility">
                    <svg viewBox="0 0 24 24"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path><circle cx="12" cy="12" r="3"></circle></svg>
                </button>
            </div>

            <label for="confirm_password">Confirm New Password</label>
            <div class="password-wrapper">
                <input type="password" id="confirm_password" name="confirm_password" minlength="8" required>
                <button type="button" class="toggle-password" onclick="togglePassword('confirm_password', this)" tabindex="-1" aria-label="Toggle password visibility">
                    <svg viewBox="0 0 24 24"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path><circle cx="12" cy="12" r="3"></circle></svg>
                </button>
            </div>

            <div class="form-actions">
                <button type="submit" class="btn btn-primary">Change Password</button>
            </div>
        </form>
    </section>
</div>
<?php render_footer(); ?>
