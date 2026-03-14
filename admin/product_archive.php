<?php
declare(strict_types=1);

// Purpose: Admin archive page — view and restore soft-deleted products.

require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/layout.php';

// Only admins can access the archive.
require_admin();
$imagesEnabled = has_product_images_table($pdo);

// Handle restore action.
if (is_post()) {
    verify_csrf();

    $action = sanitize_input($_POST['action'] ?? '');
    $id = to_int($_POST['id'] ?? 0);

    if ($action === 'restore' && $id > 0) {
        try {
            $stmt = $pdo->prepare('UPDATE products SET archived_at = NULL WHERE id = :id AND archived_at IS NOT NULL');
            $stmt->execute(['id' => $id]);

            if ($stmt->rowCount() === 0) {
                set_flash('error', 'Product not found or already active.');
            } else {
                set_flash('success', 'Product restored successfully.');
            }
        } catch (PDOException $exception) {
            set_flash('error', 'Unable to restore product.');
        }
        redirect('admin/product_archive.php');
    }
}

// Load archived products.
$sql = $imagesEnabled
    ? 'SELECT p.id, p.name, p.size, p.price, p.stock, p.archived_at, pi.image_path
       FROM products p
       LEFT JOIN product_images pi ON pi.product_id = p.id
       WHERE p.archived_at IS NOT NULL'
    : 'SELECT p.id, p.name, p.size, p.price, p.stock, p.archived_at, "" AS image_path
       FROM products p
       WHERE p.archived_at IS NOT NULL';
$sql .= ' ORDER BY p.archived_at DESC';

$stmt = $pdo->prepare($sql);
$stmt->execute();
$archived = $stmt->fetchAll();

render_header('Product Archive', 'admin/product_archive.php');
?>
<section class="card">
    <div class="section-head">
        <h3>Archived Products</h3>
        <a class="btn btn-secondary" href="<?= e(url('admin/products.php')) ?>">← Back to Products</a>
    </div>

    <div class="table-wrap">
        <table>
            <thead>
            <tr>
                <th>ID</th>
                <th>Photo</th>
                <th>Name</th>
                <th>Size</th>
                <th>Price</th>
                <th>Stock</th>
                <th>Archived</th>
                <th>Actions</th>
            </tr>
            </thead>
            <tbody>
            <?php if (!$archived): ?>
                <tr><td colspan="8" class="muted">No archived products.</td></tr>
            <?php endif; ?>
            <?php foreach ($archived as $product): ?>
                <tr>
                    <td><?= e((string) $product['id']) ?></td>
                    <td><img class="product-thumb" src="<?= e(product_image_url((string) ($product['image_path'] ?? ''))) ?>" alt="<?= e($product['name']) ?>"></td>
                    <td><?= e($product['name']) ?></td>
                    <td><span class="size-badge"><?= e((string) ($product['size'] ?? 'M')) ?></span></td>
                    <td><?= e(money((float) $product['price'])) ?></td>
                    <td><?= e((string) $product['stock']) ?></td>
                    <td><?= e((string) $product['archived_at']) ?></td>
                    <td class="actions">
                        <form method="post" action="<?= e(url('admin/product_archive.php')) ?>" onsubmit="return confirm('Restore this product?');">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="restore">
                            <input type="hidden" name="id" value="<?= e((string) $product['id']) ?>">
                            <button type="submit" class="btn btn-primary">Restore</button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>
<?php render_footer(); ?>
