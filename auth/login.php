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
    verify_csrf();

    $username = sanitize_input($_POST['username'] ?? '');
    $password = (string) ($_POST['password'] ?? '');

    // Keep typed username so form can re-render with previous value.
    set_old(['username' => $username]);

    // Validate required fields.
    if ($username === '' || $password === '') {
        set_flash('error', 'Username and password are required.');
        redirect('auth/login.php');
    }

    // Rate-limit: block after 5 failed attempts within 15 minutes.
    $clientIp = (string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
    try {
        $attemptStmt = $pdo->prepare(
            'SELECT COUNT(*) FROM login_attempts
             WHERE (username = :username OR ip_address = :ip)
               AND attempted_at > DATE_SUB(NOW(), INTERVAL 15 MINUTE)'
        );
        $attemptStmt->execute(['username' => $username, 'ip' => $clientIp]);
        $recentAttempts = (int) $attemptStmt->fetchColumn();
        if ($recentAttempts >= 5) {
            set_flash('error', 'Too many login attempts. Please wait 15 minutes before trying again.');
            redirect('auth/login.php');
        }
    } catch (Throwable) {
        // Don't block login if rate-limit check fails (table may not exist yet).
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
        // Record failed login attempt for rate limiting.
        try {
            $logStmt = $pdo->prepare('INSERT INTO login_attempts (username, ip_address) VALUES (:username, :ip)');
            $logStmt->execute(['username' => $username, 'ip' => $clientIp]);
        } catch (Throwable) {}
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

    // Restore saved cart from database if it exists.
    try {
        $cartStmt = $pdo->prepare('SELECT cart_data FROM saved_carts WHERE user_id = :uid LIMIT 1');
        $cartStmt->execute(['uid' => (int) $user['id']]);
        $savedCart = $cartStmt->fetchColumn();
        if ($savedCart) {
            $cartData = json_decode($savedCart, true);
            if (is_array($cartData) && $cartData) {
                $_SESSION['cart'] = $cartData;
            }
            // Remove saved cart after restoring.
            $delStmt = $pdo->prepare('DELETE FROM saved_carts WHERE user_id = :uid');
            $delStmt->execute(['uid' => (int) $user['id']]);
        }
    } catch (Throwable) {
        // Don't block login if cart restore fails.
    }

    set_flash('success', 'Login successful.');
    redirect_by_role();
}

render_header('Login');
?>
<div class="auth-wrap">
    <form class="card auth-card" method="post" action="<?= e(url('auth/login.php')) ?>" novalidate>
        <?= csrf_field() ?>
        <div style="text-align: center; margin-bottom: 16px;">
            <img src="<?= e(url('assets/uploads/products/flexfitlogo.png')) ?>" alt="FlexFit Logo" class="auth-logo">
        </div>
        <h2 class="auth-title">FlexFit Apparel</h2>
        <p class="auth-subtitle">Login to Your Account</p>

        <label for="username">Username</label>
        <input type="text" id="username" name="username" value="<?= old('username') ?>" maxlength="30" required>

        <label for="password">Password</label>
        <div class="password-wrapper">
            <input type="password" id="password" name="password" required>
            <button type="button" class="toggle-password" onclick="togglePassword('password', this)" tabindex="-1" aria-label="Toggle password visibility">
                <svg viewBox="0 0 24 24"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path><circle cx="12" cy="12" r="3"></circle></svg>
            </button>
        </div>

        <button type="submit" class="btn btn-primary">Login</button>

        <hr class="auth-divider">
        <p class="auth-switch">Don't have an account? <a href="<?= e(url('auth/register.php')) ?>">Sign Up</a></p>
    </form>
</div>
<?php render_footer(); ?>
