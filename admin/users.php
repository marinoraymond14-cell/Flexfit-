<?php
declare(strict_types=1);

// Purpose: Admin account listing page with management shortcuts.

require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/layout.php';

// Users management page is admin-only.
require_admin();

$approvalEnabled = has_account_approval_status($pdo);

$searchTerm = sanitize_input($_GET['q'] ?? '');

// Load account list for admin review.
$sql = $approvalEnabled
    ? 'SELECT id, username, email, role, approval_status, created_at FROM accounts'
    : 'SELECT id, username, email, role, created_at FROM accounts';

$params = [];
if ($searchTerm !== '') {
    $sql .= ' WHERE username LIKE :q1 OR email LIKE :q2';
    $params['q1'] = '%' . $searchTerm . '%';
    $params['q2'] = '%' . $searchTerm . '%';
}

$sql .= ' ORDER BY role ASC, username ASC';

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$accounts = $stmt->fetchAll();

// Headline metrics for quick visibility.
$totalAccounts = count($accounts);
$adminCount = count(array_filter($accounts, static fn (array $account): bool => ($account['role'] ?? '') === 'admin'));
$userCount = $totalAccounts - $adminCount;
$pendingCount = $approvalEnabled
    ? count(array_filter($accounts, static fn (array $account): bool => ($account['approval_status'] ?? 'approved') !== 'approved'))
    : 0;

// Render account table.
render_header('Users Management', 'admin/users.php');
?>
<div class="metrics-grid">
    <div class="card metric-card"><h3>Total Accounts</h3><p><?= e((string) $totalAccounts) ?></p></div>
    <div class="card metric-card"><h3>Admins</h3><p><?= e((string) $adminCount) ?></p></div>
    <div class="card metric-card"><h3>Cashiers/Users</h3><p><?= e((string) $userCount) ?></p></div>
    <?php if ($approvalEnabled): ?>
        <div class="card metric-card"><h3>Pending Approval</h3><p><?= e((string) $pendingCount) ?></p></div>
    <?php endif; ?>
</div>

<section class="card">
    <h3>All Accounts</h3>
    
    <?php if ($searchTerm !== ''): ?>
        <p class="muted">Search results for: <strong><?= e($searchTerm) ?></strong></p>
    <?php endif; ?>

    <div class="table-wrap">
        <table>
            <thead>
            <tr>
                <th>ID</th>
                <th>Username</th>
                <th>Email</th>
                <th>Role</th>
                <?php if ($approvalEnabled): ?>
                    <th>Approval</th>
                <?php endif; ?>
                <th>Created</th>
                <th>Actions</th>
            </tr>
            </thead>
            <tbody>
            <?php if (!$accounts): ?>
                <tr><td colspan="<?= $approvalEnabled ? '7' : '6' ?>" class="muted">No accounts found.</td></tr>
            <?php endif; ?>
            <?php foreach ($accounts as $account): ?>
                <?php $approvalStatus = (string) ($account['approval_status'] ?? 'approved'); ?>
                <tr>
                    <td><?= e((string) $account['id']) ?></td>
                    <td><?= e($account['username']) ?></td>
                    <td><?= e((string) ($account['email'] ?? '')) ?></td>
                    <td><span class="role-badge role-<?= e($account['role']) ?>"><?= e(strtoupper((string) $account['role'])) ?></span></td>
                    <?php if ($approvalEnabled): ?>
                        <td>
                            <span class="role-badge role-<?= e($approvalStatus) ?>">
                                <?= e(strtoupper($approvalStatus)) ?>
                            </span>
                        </td>
                    <?php endif; ?>
                    <td><?= e((string) $account['created_at']) ?></td>
                    <td class="actions">
                        <a class="btn btn-secondary" href="<?= e(url('admin/user_edit.php?id=' . (int) $account['id'])) ?>">Manage</a>
                        <?php if ((string) $account['role'] === 'user'): ?>
                            <a class="btn btn-primary" href="<?= e(url('admin/user_history.php?id=' . (int) $account['id'])) ?>" style="background: #111; color: #fff; margin-left: 4px;">View History</a>
                        <?php endif; ?>
                        <?php if ($approvalEnabled && $approvalStatus !== 'approved'): ?>
                            <form method="post" action="<?= e(url('admin/user_approve.php')) ?>" style="display: inline-block; margin-left: 4px;">
                                <?= csrf_field() ?>
                                <input type="hidden" name="id" value="<?= e((string) $account['id']) ?>">
                                <button type="submit" class="btn btn-primary">Approve</button>
                            </form>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>
<?php render_footer(); ?>

