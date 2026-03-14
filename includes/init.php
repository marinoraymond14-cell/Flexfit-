<?php
declare(strict_types=1);

// Purpose: App bootstrap. Loads config/helpers, starts session, and exposes PDO connection.

// Valid product sizes for clothing items.
const PRODUCT_SIZES = ['XS', 'S', 'M', 'L', 'XL', 'XXL'];

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/auth.php';

if (session_status() !== PHP_SESSION_ACTIVE) {
    // Detect HTTPS so cookie security can be set correctly.
    $isHttps = isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';

    // Harden session behavior against fixation and script access.
    ini_set('session.use_strict_mode', '1');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);

    // Start the session after security settings are applied.
    session_start();
}

// Send HTTP security headers to harden against common attacks.
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('X-XSS-Protection: 1; mode=block');
header('Referrer-Policy: strict-origin-when-cross-origin');

// Enforce session idle timeout (30 minutes of inactivity).
if (isset($_SESSION['last_activity']) && time() - $_SESSION['last_activity'] > 1800) {
    // Session expired — destroy and redirect to login.
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], (bool) $params['secure'], (bool) $params['httponly']);
    }
    session_destroy();
    session_start();
    $_SESSION['flashes'][] = ['type' => 'error', 'message' => 'Session expired due to inactivity. Please log in again.'];
    header('Location: ' . rtrim(BASE_URL, '/') . '/auth/login.php');
    exit;
}
$_SESSION['last_activity'] = time();

// Make PDO available for every page that includes init.php.
$pdo = get_pdo();

// Ensure optional product image table exists for admin upload / POS preview features.
try {
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS product_images (
            product_id INT NOT NULL PRIMARY KEY,
            image_path VARCHAR(255) DEFAULT NULL,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            CONSTRAINT fk_product_images_product
                FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
    );
} catch (Throwable) {
    // Keep app usable even if schema migration cannot run automatically.
}

// Ensure user approval columns exist for admin-approval registration flow.
try {
    $checkStmt = $pdo->query("SHOW COLUMNS FROM accounts LIKE 'approval_status'");
    $approvalStatusExists = $checkStmt && $checkStmt->fetchColumn() !== false;
    if (!$approvalStatusExists) {
        $pdo->exec(
            "ALTER TABLE accounts
             ADD COLUMN approval_status ENUM('pending', 'approved') NOT NULL DEFAULT 'approved' AFTER role"
        );
    }
} catch (Throwable) {
    // Keep app usable even if schema migration cannot run automatically.
}

// Ensure products table has a size column for clothing sizes.
try {
    $sizeCheck = $pdo->query("SHOW COLUMNS FROM products LIKE 'size'");
    if ($sizeCheck && $sizeCheck->fetchColumn() === false) {
        $pdo->exec(
            "ALTER TABLE products ADD COLUMN size VARCHAR(4) NOT NULL DEFAULT 'M' AFTER name"
        );
    }
} catch (Throwable) {
    // Keep app usable even if schema migration cannot run automatically.
}

// Ensure products table has an archived_at column for soft-delete / archive feature.
try {
    $archiveCheck = $pdo->query("SHOW COLUMNS FROM products LIKE 'archived_at'");
    if ($archiveCheck && $archiveCheck->fetchColumn() === false) {
        $pdo->exec(
            "ALTER TABLE products ADD COLUMN archived_at DATETIME DEFAULT NULL"
        );
    }
} catch (Throwable) {
    // Keep app usable even if schema migration cannot run automatically.
}

// Ensure sales table has a payment_method column.
try {
    $pmCheck = $pdo->query("SHOW COLUMNS FROM sales LIKE 'payment_method'");
    if ($pmCheck && $pmCheck->fetchColumn() === false) {
        $pdo->exec(
            "ALTER TABLE sales ADD COLUMN payment_method VARCHAR(30) NOT NULL DEFAULT 'Cash' AFTER total_amount"
        );
    }
} catch (Throwable) {
    // Keep app usable even if schema migration cannot run automatically.
}

// Ensure saved_carts table exists for persistent cart across logout/login.
try {
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS saved_carts (
            user_id INT NOT NULL PRIMARY KEY,
            cart_data TEXT NOT NULL,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            CONSTRAINT fk_saved_carts_user FOREIGN KEY (user_id) REFERENCES accounts(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
    );
} catch (Throwable) {
    // Keep app usable even if schema migration cannot run automatically.
}

// Ensure login_attempts table exists for brute-force rate limiting.
try {
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS login_attempts (
            id INT AUTO_INCREMENT PRIMARY KEY,
            username VARCHAR(60) NOT NULL,
            ip_address VARCHAR(45) NOT NULL,
            attempted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_username_time (username, attempted_at),
            INDEX idx_ip_time (ip_address, attempted_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
    );
} catch (Throwable) {
    // Keep app usable even if schema migration cannot run automatically.
}
