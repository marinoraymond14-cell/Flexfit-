<?php
declare(strict_types=1);

// Purpose: Handle user registration with validation, hashing, and account creation.

require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/layout.php';

// Already-authenticated users are redirected out of registration.
if (is_logged_in()) {
    redirect_by_role();
}

// Process registration when form is submitted.
if (is_post()) {
    verify_csrf();

    $username = sanitize_input($_POST['username'] ?? '');
    $email = strtolower(sanitize_input($_POST['email'] ?? ''));
    $password = (string) ($_POST['password'] ?? '');
    $confirmPassword = (string) ($_POST['confirm_password'] ?? '');

    // Persist form values for better UX if validation fails.
    set_old([
        'username' => $username,
        'email' => $email,
    ]);

    $errors = [];

    // Validate username/email/password fields.
    if ($username === '' || !preg_match('/^[A-Za-z0-9_]{3,30}$/', $username)) {
        $errors[] = 'Username must be 3-30 characters and contain only letters, numbers, and underscores.';
    }

    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errors[] = 'A valid email address is required.';
    }

    if (strlen($password) < 8) {
        $errors[] = 'Password must be at least 8 characters.';
    }

    if (!preg_match('/[A-Z]/', $password)) {
        $errors[] = 'Password must contain at least one uppercase letter.';
    }

    if (!preg_match('/[0-9]/', $password)) {
        $errors[] = 'Password must contain at least one number.';
    }

    if ($password !== $confirmPassword) {
        $errors[] = 'Password confirmation does not match.';
    }

    // Check duplicate username/email only if field validation passed.
    if (!$errors) {
        $checkStmt = $pdo->prepare('SELECT username, email FROM accounts WHERE username = :username OR email = :email LIMIT 1');
        $checkStmt->execute([
            'username' => $username,
            'email' => $email,
        ]);
        $existing = $checkStmt->fetch();

        if ($existing) {
            if (($existing['username'] ?? '') === $username) {
                $errors[] = 'Username already exists.';
            }
            if (($existing['email'] ?? '') === $email) {
                $errors[] = 'Email already exists.';
            }
        }
    }

    // Return with flash message when any validation issue exists.
    if ($errors) {
        set_flash('error', implode(' ', $errors));
        redirect('auth/register.php');
    }

    // Hash password and create standard user account.
    $hashedPassword = password_hash($password, PASSWORD_DEFAULT);
    if (has_account_approval_status($pdo)) {
        $stmt = $pdo->prepare(
            'INSERT INTO accounts (username, email, password, role, approval_status)
             VALUES (:username, :email, :password, :role, :approval_status)'
        );
        $stmt->execute([
            'username' => $username,
            'email' => $email,
            'password' => $hashedPassword,
            'role' => 'user',
            'approval_status' => 'pending',
        ]);
    } else {
        $stmt = $pdo->prepare('INSERT INTO accounts (username, email, password, role) VALUES (:username, :email, :password, :role)');
        $stmt->execute([
            'username' => $username,
            'email' => $email,
            'password' => $hashedPassword,
            'role' => 'user',
        ]);
    }

    // Clear temporary form state and send user to login.
    clear_old();
    if (has_account_approval_status($pdo)) {
        set_flash('success', 'Registration submitted. Please wait for admin approval before logging in.');
    } else {
        set_flash('success', 'Registration completed. You can now log in.');
    }
    redirect('auth/login.php');
}

render_header('Register');
?>
<div class="auth-wrap">
    <form class="card auth-card" method="post" action="<?= e(url('auth/register.php')) ?>" novalidate>
        <?= csrf_field() ?>
        <div style="text-align: center; margin-bottom: 16px;">
            <img src="<?= e(url('assets/uploads/products/flexfitlogo.png')) ?>" alt="FlexFit Logo" class="auth-logo">
        </div>
        <h2 class="auth-title">FlexFit Apparel</h2>
        <p class="auth-subtitle">Create Your Account</p>

        <label for="username">Username</label>
        <input type="text" id="username" name="username" value="<?= old('username') ?>" maxlength="30" required>

        <label for="email">Email</label>
        <input type="email" id="email" name="email" value="<?= old('email') ?>" maxlength="120" required>

        <label for="password">Password</label>
        <div class="password-wrapper">
            <input type="password" id="password" name="password" minlength="8" required>
            <button type="button" class="toggle-password" onclick="togglePassword('password', this)" tabindex="-1" aria-label="Toggle password visibility">
                <svg viewBox="0 0 24 24"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path><circle cx="12" cy="12" r="3"></circle></svg>
            </button>
        </div>

        <label for="confirm_password">Confirm Password</label>
        <div class="password-wrapper">
            <input type="password" id="confirm_password" name="confirm_password" minlength="8" required>
            <button type="button" class="toggle-password" onclick="togglePassword('confirm_password', this)" tabindex="-1" aria-label="Toggle password visibility">
                <svg viewBox="0 0 24 24"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path><circle cx="12" cy="12" r="3"></circle></svg>
            </button>
        </div>

        <button type="submit" class="btn btn-primary">Register</button>

        <hr class="auth-divider">
        <p class="auth-switch">Already have an account? <a href="<?= e(url('auth/login.php')) ?>">Login here</a></p>
    </form>
</div>
<?php render_footer(); ?>

