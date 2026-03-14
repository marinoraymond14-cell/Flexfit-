<?php
declare(strict_types=1);

// Purpose: Admin endpoint to approve pending user accounts.

require_once __DIR__ . '/../includes/init.php';

require_admin();

if (!is_post()) {
    redirect('admin/users.php');
}
verify_csrf();

if (!has_account_approval_status($pdo)) {
    set_flash('error', 'Account approval feature is not available on this database.');
    redirect('admin/users.php');
}

$id = to_int($_POST['id'] ?? 0);
if ($id <= 0) {
    set_flash('error', 'Invalid account ID.');
    redirect('admin/users.php');
}

$stmt = $pdo->prepare('SELECT id, username, approval_status FROM accounts WHERE id = :id LIMIT 1');
$stmt->execute(['id' => $id]);
$account = $stmt->fetch();

if (!$account) {
    set_flash('error', 'Account not found.');
    redirect('admin/users.php');
}

if (($account['approval_status'] ?? 'pending') === 'approved') {
    set_flash('success', 'Account is already approved.');
    redirect('admin/users.php');
}

$approveStmt = $pdo->prepare("UPDATE accounts SET approval_status = 'approved' WHERE id = :id");
$approveStmt->execute(['id' => $id]);

set_flash('success', 'Account approved successfully.');
redirect('admin/users.php');
