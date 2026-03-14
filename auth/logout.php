<?php
declare(strict_types=1);

// Purpose: End session securely, save cart to DB, and redirect user to the login page.

require_once __DIR__ . '/../includes/init.php';

// Logout must be a POST request with valid CSRF token.
if (!is_post()) {
    redirect('auth/login.php');
}
verify_csrf();

// If session exists, save cart to DB before logging out.
if (is_logged_in()) {
    $user = current_user();

    // Persist cart to saved_carts table so it survives across sessions.
    if ($user && !empty($_SESSION['cart'])) {
        try {
            $cartJson = json_encode($_SESSION['cart']);
            $saveStmt = $pdo->prepare(
                'INSERT INTO saved_carts (user_id, cart_data) VALUES (:uid, :data)
                 ON DUPLICATE KEY UPDATE cart_data = :data2, updated_at = CURRENT_TIMESTAMP'
            );
            $saveStmt->execute([
                'uid' => (int) $user['id'],
                'data' => $cartJson,
                'data2' => $cartJson,
            ]);
        } catch (Throwable) {
            // Don't block logout if cart save fails.
        }
    }

    logout_user();
}

// Start a fresh session so logout flash can be displayed on next page.
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

// Inform user and redirect back to login screen.
set_flash('success', 'You have been logged out.');
redirect('auth/login.php');
