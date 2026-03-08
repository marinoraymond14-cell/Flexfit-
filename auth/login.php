<?php
declare(strict_types=1);

// Purpose: Handle account login validation, session login, and role-based redirect.

require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/layout.php';

// Logged-in users should not open login again; send them to their role page.
if (is_logged_in()) {
    redirect_by_role();
}

// Process submitted login form.
if (is_post()) {
    $username = sanitize_input($_POST['username'] ?? '');
    $password = (string) ($_POST['password'] ?? '');

    // Keep typed username so form can re-render with previous value.
    set_old(['username' => $username]);

    // Validate required fields.
    if ($username === '' || $password === '') {
        set_flash('error', 'Username and password are required.');
        redirect('auth/login.php');
    }

    $approvalEnabled = has_account_approval_status($pdo);

    // Fetch account by username using a prepared statement.
    $sql = $approvalEnabled
        ? 'SELECT id, username, password, role, approval_status FROM accounts WHERE username = :username LIMIT 1'
        : 'SELECT id, username, password, role FROM accounts WHERE username = :username LIMIT 1';
    $stmt = $pdo->prepare($sql);
    $stmt->execute(['username' => $username]);
    $user = $stmt->fetch();

    // Verify hashed password and reject invalid credentials.
    if (!$user || !password_verify($password, (string) $user['password'])) {
        set_flash('error', 'Invalid username or password.');
        redirect('auth/login.php');
    }

    if ($approvalEnabled && ($user['approval_status'] ?? 'pending') !== 'approved') {
        set_flash('error', 'Your account is pending admin approval.');
        redirect('auth/login.php');
    }

    // Save user session and route to the correct module.
    login_user($user);
    clear_old();
    set_flash('success', 'Login successful.');
    redirect_by_role();
}

render_header('Login');
?>
<div class="auth-wrap">
    <form class="card auth-card" method="post" action="<?= e(url('auth/login.php')) ?>" novalidate>
        <div style="text-align: center; margin-bottom: 16px;">
            <img src="<?= e(url('assets/uploads/products/flexfitlogo.png')) ?>" alt="FlexFit Logo" style="max-height: 80px; width: auto; border-radius: 6px; filter: brightness(0) invert(0);">
        </div>
        <h2 class="auth-title">FlexFit Apparel</h2>
        <p class="auth-subtitle">Login to Your Account</p>

        <label for="username">Username</label>
        <input type="text" id="username" name="username" value="<?= old('username') ?>" maxlength="30" required>

        <label for="password">Password</label>
        <input type="password" id="password" name="password" required>

        <button type="submit" class="btn btn-primary">Login</button>

        <hr class="auth-divider">
        <p class="auth-switch">Don't have an account? <a href="<?= e(url('auth/register.php')) ?>">Sign Up</a></p>
    </form>
</div>
<?php render_footer(); ?>
