<?php
declare(strict_types=1);

// Purpose: End session securely and redirect user to the login page.

require_once __DIR__ . '/../includes/init.php';

// If session exists, destroy it securely.
if (is_logged_in()) {
    logout_user();
}

// Start a fresh session so logout flash can be displayed on next page.
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

// Inform user and redirect back to login screen.
set_flash('success', 'You have been logged out.');
redirect('auth/login.php');

