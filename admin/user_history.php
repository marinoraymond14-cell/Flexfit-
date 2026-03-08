<?php
declare(strict_types=1);

// Purpose: Display all past orders and lifetime spend for a specific active user/customer.

require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/layout.php';

// Users management page is admin-only.
require_admin();

$userId = to_int($_GET['id'] ?? 0);

if ($userId <= 0) {
    set_flash('error', 'Invalid User ID.');
    redirect('admin/users.php');
}

// Fetch the user's basic info
$userStmt = $pdo->prepare('SELECT id, username, email, created_at FROM accounts WHERE id = :id LIMIT 1');
$userStmt->execute(['id' => $userId]);
$targetUser = $userStmt->fetch();

if (!$targetUser) {
    set_flash('error', 'User not found.');
    redirect('admin/users.php');
}

// Fetch lifetime total
$totalStmt = $pdo->prepare('SELECT COALESCE(SUM(total_amount), 0) FROM sales WHERE cashier_id = :usr');
$totalStmt->execute(['usr' => $userId]);
$lifetimeSpend = (float) $totalStmt->fetchColumn();

// Fetch order history
$historyStmt = $pdo->prepare('
    SELECT s.id AS sale_id, s.total_amount, s.created_at,
           COUNT(si.id) AS unique_items,
           SUM(si.quantity) AS total_items
    FROM sales s
    LEFT JOIN sales_items si ON si.sale_id = s.id
    WHERE s.cashier_id = :usr
    GROUP BY s.id
    ORDER BY s.created_at DESC
');
$historyStmt->execute(['usr' => $userId]);
$orders = $historyStmt->fetchAll();

render_header('Customer History: ' . e($targetUser['username']), 'admin/users.php');
?>
<div class="user-history-view">
    <div class="card" style="margin-bottom: 24px;">
        <div class="dashboard-card-head">
            <h3>Customer Profile</h3>
            <a href="<?= e(url('admin/users.php')) ?>" class="btn btn-secondary">← Back to Users</a>
        </div>
        <p style="margin-top: 12px; font-size: 1.1rem;">
            <strong><?= e($targetUser['username']) ?></strong> 
            <?= e((string) ($targetUser['email'] ?? '')) ? ' (' . e((string) $targetUser['email']) . ')' : '' ?>
        </p>
        <p class="muted">Joined: <?= e(date('M d, Y', strtotime((string) $targetUser['created_at']))) ?></p>
        
        <div style="margin-top: 24px; padding-top: 16px; border-top: 1px solid #e5e5e5; display: flex; gap: 40px;">
            <div>
                <span class="muted" style="display: block; font-size: 0.85rem; text-transform: uppercase;">Total Orders</span>
                <span style="font-size: 1.5rem; font-weight: 800;"><?= e((string) count($orders)) ?></span>
            </div>
            <div>
                <span class="muted" style="display: block; font-size: 0.85rem; text-transform: uppercase;">Lifetime Spend</span>
                <span style="font-size: 1.5rem; font-weight: 800; color: #111;"><?= e(money($lifetimeSpend)) ?></span>
            </div>
        </div>
    </div>

    <section class="card">
        <h3>Order History</h3>
        <?php if (!$orders): ?>
            <p class="muted" style="margin-top: 16px;">This customer hasn't placed any orders yet.</p>
        <?php else: ?>
            <div class="table-wrap" style="margin-top: 16px;">
                <table>
                    <thead>
                        <tr>
                            <th>Receipt / ID</th>
                            <th>Date</th>
                            <th>Total Items</th>
                            <th>Unique Products</th>
                            <th>Total Amount</th>
                            <th>Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($orders as $order): ?>
                            <tr>
                                <td><strong>#<?= e(str_pad((string) $order['sale_id'], 6, '0', STR_PAD_LEFT)) ?></strong></td>
                                <td><?= e(date('M d, Y h:i A', strtotime((string) $order['created_at']))) ?></td>
                                <td><?= e((string) ($order['total_items'] ?? 0)) ?></td>
                                <td><?= e((string) ($order['unique_items'] ?? 0)) ?></td>
                                <td><strong><?= e(money((float) $order['total_amount'])) ?></strong></td>
                                <td class="actions">
                                    <a class="btn btn-secondary" href="<?= e(url('pos/receipt.php?id=' . (int) $order['sale_id'])) ?>" target="_blank">View Receipt</a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>
</div>
<?php render_footer(); ?>
