<?php
declare(strict_types=1);

// Purpose: Admin product update endpoint and edit form processing.

require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/layout.php';

// Restrict edit-product route to admins.
require_admin();
$imagesEnabled = has_product_images_table($pdo);
$serverUploadLimit = (string) (ini_get('upload_max_filesize') ?: '2M');

// Validate and load the target product.
$id = to_int($_GET['id'] ?? 0);
if ($id <= 0) {
    set_flash('error', 'Invalid product ID.');
    redirect('admin/products.php');
}

$productQuery = $imagesEnabled
    ? 'SELECT p.id, p.name, p.size, p.price, p.stock, pi.image_path
       FROM products p
       LEFT JOIN product_images pi ON pi.product_id = p.id
       WHERE p.id = :id
       LIMIT 1'
    : 'SELECT p.id, p.name, p.size, p.price, p.stock, "" AS image_path
       FROM products p
       WHERE p.id = :id
       LIMIT 1';

$productStmt = $pdo->prepare($productQuery);
$productStmt->execute(['id' => $id]);
$product = $productStmt->fetch();

if (!$product) {
    set_flash('error', 'Product not found.');
    redirect('admin/products.php');
}

// Process submitted updates.
if (is_post()) {
    verify_csrf();

    $name = sanitize_input($_POST['name'] ?? '');
    $size = sanitize_input($_POST['size'] ?? 'M');
    $price = (float) ($_POST['price'] ?? 0);
    $stock = to_int($_POST['stock'] ?? 0, -1);

    // Persist user input for form re-render on error.
    set_old(['name' => $name, 'size' => $size, 'price' => (string) $price, 'stock' => (string) $stock]);

    // Validate updated values.
    $errors = [];
    if ($name === '' || strlen($name) > 120) {
        $errors[] = 'Clothing item name is required and must be 120 characters or less.';
    }
    if ($price < 0) {
        $errors[] = 'Price must be 0 or greater.';
    }
    if ($stock < 0) {
        $errors[] = 'Stock must be 0 or greater.';
    }
    if (!in_array($size, PRODUCT_SIZES, true)) {
        $errors[] = 'Please select a valid size.';
    }
    if (!$imagesEnabled && (($_FILES['image']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE)) {
        $errors[] = 'Image storage is not available yet. Please contact admin to run DB migration.';
    }

    if ($errors) {
        set_flash('error', implode(' ', $errors));
        redirect('admin/product_edit.php?id=' . $id);
    }

    $existingImagePath = (string) ($product['image_path'] ?? '');
    $newImagePath = null;

    try {
        $pdo->beginTransaction();

        // Write updates to database.
        $updateStmt = $pdo->prepare('UPDATE products SET name = :name, size = :size, price = :price, stock = :stock WHERE id = :id');
        $updateStmt->execute([
            'name' => $name,
            'size' => $size,
            'price' => $price,
            'stock' => $stock,
            'id' => $id,
        ]);

        if ($imagesEnabled) {
            $newImagePath = upload_product_image($_FILES['image'] ?? []);
        }
        if ($imagesEnabled && $newImagePath !== null) {
            $imageStmt = $pdo->prepare(
                'INSERT INTO product_images (product_id, image_path)
                 VALUES (:product_id, :image_path)
                 ON DUPLICATE KEY UPDATE image_path = VALUES(image_path)'
            );
            $imageStmt->execute([
                'product_id' => $id,
                'image_path' => $newImagePath,
            ]);
        }

        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        if ($newImagePath !== null) {
            delete_product_image_file($newImagePath);
        }

        set_flash('error', 'Unable to update clothing item. Please try again.');
        error_log('Product edit error: ' . $exception->getMessage());
        redirect('admin/product_edit.php?id=' . $id);
    }

    if ($newImagePath !== null && $existingImagePath !== '') {
        delete_product_image_file($existingImagePath);
    }

    // Notify and return to products list.
    clear_old();
    set_flash('success', 'Clothing item updated successfully.');
    redirect('admin/products.php');
}

render_header('Edit Clothing Item', 'admin/products.php');
?>
<section class="card form-card">
    <h3>Edit Clothing Item</h3>
    <form method="post" action="<?= e(url('admin/product_edit.php?id=' . $id)) ?>" enctype="multipart/form-data">
        <?= csrf_field() ?>
        <label for="name">Clothing Item Name</label>
        <input type="text" id="name" name="name" value="<?= old('name', (string) $product['name']) ?>" maxlength="120" required>

        <label for="size">Size</label>
        <select id="size" name="size" required>
            <?php foreach (PRODUCT_SIZES as $s): ?>
                <option value="<?= e($s) ?>" <?= old('size', (string) ($product['size'] ?? 'M')) === $s ? 'selected' : '' ?>><?= e($s) ?></option>
            <?php endforeach; ?>
        </select>

        <label for="price">Price</label>
        <input type="number" id="price" name="price" step="0.01" min="0" value="<?= old('price', (string) $product['price']) ?>" required>

        <label for="stock">Stock</label>
        <input type="number" id="stock" name="stock" min="0" value="<?= old('stock', (string) $product['stock']) ?>" required>

        <label>Current Image</label>
        <div class="product-image-preview-wrap">
            <img class="product-image-preview" src="<?= e(product_image_url((string) ($product['image_path'] ?? ''))) ?>" alt="Current clothing item image">
        </div>

        <label for="image">Replace Image (JPG/PNG/WEBP, max <?= e($serverUploadLimit) ?> server limit)</label>
        <input type="file" id="image" name="image" accept="image/jpeg,image/png,image/webp" <?= $imagesEnabled ? '' : 'disabled' ?>>
        <?php if (!$imagesEnabled): ?>
            <p class="muted">Image upload is temporarily disabled (table setup needed).</p>
        <?php endif; ?>

        <div class="form-actions">
            <button type="submit" class="btn btn-primary">Update</button>
            <a class="btn btn-secondary" href="<?= e(url('admin/products.php')) ?>">Cancel</a>
        </div>
    </form>
</section>
<?php render_footer(); ?>
