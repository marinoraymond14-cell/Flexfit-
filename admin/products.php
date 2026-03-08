<?php
declare(strict_types=1);

// Purpose: Admin product list with search, low-stock alerts, and actions.

require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/layout.php';

// Only admins can access product management.
require_admin();
$imagesEnabled = has_product_images_table($pdo);
$searchTerm = sanitize_input($_GET['q'] ?? '');

// Build optional product-name search filter.
$sql = $imagesEnabled
    ? 'SELECT p.id, p.name, p.size, p.price, p.stock, p.updated_at, pi.image_path
       FROM products p
       LEFT JOIN product_images pi ON pi.product_id = p.id'
    : 'SELECT p.id, p.name, p.size, p.price, p.stock, p.updated_at, "" AS image_path
       FROM products p';
$params = [];
if ($searchTerm !== '') {
    $sql .= ' WHERE p.name LIKE :keyword';
    $params['keyword'] = '%' . $searchTerm . '%';
}
$sql .= ' ORDER BY p.name ASC';

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$products = $stmt->fetchAll();

// Get low-stock list for the warning banner.
$lowStockStmt = $pdo->prepare('SELECT name, stock FROM products WHERE stock <= :threshold ORDER BY stock ASC, name ASC');
$lowStockStmt->execute(['threshold' => LOW_STOCK_THRESHOLD]);
$lowStockProducts = $lowStockStmt->fetchAll();

// Render table + actions (create/edit/delete).
render_header('Clothing Products', 'admin/products.php');
?>
<section class="card">
    <div class="section-head">
        <h3>Clothing Inventory Management</h3>
        <a class="btn btn-primary" href="<?= e(url('admin/product_create.php')) ?>">Add Clothing Item</a>
    </div>

    <?php if ($searchTerm !== ''): ?>
        <p class="muted">Search results for: <strong><?= e($searchTerm) ?></strong></p>
    <?php endif; ?>

    <?php if ($lowStockProducts): ?>
        <div class="low-stock-banner">
            <strong>Low Stock Clothing Alert:</strong>
            <?php foreach ($lowStockProducts as $index => $item): ?>
                <?= e($item['name']) ?> (<?= e((string) $item['stock']) ?>)<?= $index < count($lowStockProducts) - 1 ? ', ' : '' ?>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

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
                <th>Updated</th>
                <th>Actions</th>
            </tr>
            </thead>
            <tbody>
            <?php if (!$products): ?>
                <tr><td colspan="8" class="muted">No clothing items found<?= $searchTerm !== '' ? ' for "' . e($searchTerm) . '"' : '' ?>.</td></tr>
            <?php endif; ?>
            <?php foreach ($products as $product): ?>
                <tr class="<?= (int) $product['stock'] <= LOW_STOCK_THRESHOLD ? 'row-alert' : '' ?>">
                    <td><?= e((string) $product['id']) ?></td>
                    <td><img class="product-thumb" src="<?= e(product_image_url((string) ($product['image_path'] ?? ''))) ?>" alt="<?= e($product['name']) ?>"></td>
                    <td><?= e($product['name']) ?></td>
                    <td><span class="size-badge"><?= e((string) ($product['size'] ?? 'M')) ?></span></td>
                    <td><?= e(money((float) $product['price'])) ?></td>
                    <td>
                        <?= e((string) $product['stock']) ?>
                        <?php if ((int) $product['stock'] <= LOW_STOCK_THRESHOLD): ?>
                            <span class="badge badge-danger" style="margin-left: 8px; font-size: 0.7rem;">Low Stock</span>
                        <?php endif; ?>
                    </td>
                    <td><?= e((string) $product['updated_at']) ?></td>
                    <td class="actions">
                        <a class="btn btn-secondary" href="<?= e(url('admin/product_edit.php?id=' . (int) $product['id'])) ?>">Edit</a>
                        <form method="post" action="<?= e(url('admin/product_delete.php')) ?>" onsubmit="return confirm('Delete this product?');">
                            <input type="hidden" name="id" value="<?= e((string) $product['id']) ?>">
                            <button type="submit" class="btn btn-danger">Delete</button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>
<?php render_footer(); ?>
