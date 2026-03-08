<?php
declare(strict_types=1);

// Purpose: Authentication/session helpers and role-based access guard functions.

function login_user(array $user): void
{
    // Regenerate session ID after login to prevent session fixation.
    session_regenerate_id(true);

    // Store only the fields needed by the app inside session.
    $_SESSION['user'] = [
        'id' => (int) $user['id'],
        'username' => (string) $user['username'],
        'role' => (string) $user['role'],
    ];
}

function logout_user(): void
{
    // Clear all in-memory session values.
    $_SESSION = [];

    // Remove the session cookie on browser side.
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(
            session_name(),
            '',
            time() - 42000,
            $params['path'],
            $params['domain'],
            (bool) $params['secure'],
            (bool) $params['httponly']
        );
    }

    // Destroy server-side session data.
    session_destroy();
}

function current_user(): ?array
{
    // Return null when there is no valid authenticated session.
    if (!isset($_SESSION['user']) || !is_array($_SESSION['user'])) {
        return null;
    }

    // Return the normalized session user data.
    return $_SESSION['user'];
}

function is_logged_in(): bool
{
    return current_user() !== null;
}

function redirect_by_role(): void
{
    // If session is missing, always return to login page.
    $user = current_user();

    if (!$user) {
        redirect('auth/login.php');
    }

    // Route admin and user roles to their proper landing pages.
    if ($user['role'] === 'admin') {
        redirect('admin/dashboard.php');
    }

    redirect('pos/index.php');
}

function require_login(): void
{
    // Block guests from protected routes.
    if (!is_logged_in()) {
        set_flash('error', 'Please log in first.');
        redirect('auth/login.php');
    }
}

function require_role(array|string $roles): void
{
    // First enforce that a user is logged in.
    require_login();

    // Normalize allowed roles to an array for unified checking.
    $allowedRoles = is_array($roles) ? $roles : [$roles];
    $user = current_user();
    if (!$user) {
        set_flash('error', 'Session expired. Please log in again.');
        redirect('auth/login.php');
    }

    // Redirect when the current role is not authorized.
    if (!in_array($user['role'], $allowedRoles, true)) {
        set_flash('error', 'You are not authorized to access that page.');
        redirect_by_role();
    }
}

function require_admin(): void
{
    require_role('admin');
}

