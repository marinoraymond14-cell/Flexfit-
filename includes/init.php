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
