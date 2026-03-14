<?php
declare(strict_types=1);

// Purpose: Admin product delete endpoint — requires admin password, soft-deletes to archive.

require_once __DIR__ . '/../includes/init.php';

// Restrict delete endpoint to admins.
require_admin();

// Enforce POST-only request for delete action.
if (!is_post()) {
    redirect('admin/products.php');
}
verify_csrf();

// Validate target product ID.
$id = to_int($_POST['id'] ?? 0);
if ($id <= 0) {
    set_flash('error', 'Invalid product ID.');
    redirect('admin/products.php');
}

// Verify admin password before allowing deletion.
$adminPassword = (string) ($_POST['admin_password'] ?? '');
if ($adminPassword === '') {
    set_flash('error', 'Admin password is required to delete a product.');
    redirect('admin/products.php');
}

$user = current_user();
$adminStmt = $pdo->prepare('SELECT password FROM accounts WHERE id = :id LIMIT 1');
$adminStmt->execute(['id' => (int) $user['id']]);
$adminRecord = $adminStmt->fetch();

if (!$adminRecord || !password_verify($adminPassword, (string) $adminRecord['password'])) {
    set_flash('error', 'Incorrect admin password. Product was not deleted.');
    redirect('admin/products.php');
}

try {
    // Soft-delete: set archived_at instead of permanent DELETE.
    $stmt = $pdo->prepare('UPDATE products SET archived_at = NOW() WHERE id = :id AND archived_at IS NULL');
    $stmt->execute(['id' => $id]);

    if ($stmt->rowCount() === 0) {
        set_flash('error', 'Product not found or already archived.');
    } else {
        set_flash('success', 'Product moved to archive.');
    }
} catch (PDOException $exception) {
    set_flash('error', 'Unable to archive product. Please try again.');
}

// Return to product listing.
redirect('admin/products.php');
