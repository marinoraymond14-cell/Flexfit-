<?php
declare(strict_types=1);

// Purpose: Admin product creation endpoint and form processing.

require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/layout.php';

// Restrict create-product route to admins.
require_admin();
$imagesEnabled = has_product_images_table($pdo);
$serverUploadLimit = (string) (ini_get('upload_max_filesize') ?: '2M');

// Handle submitted form data.
if (is_post()) {
    verify_csrf();

    $name = sanitize_input($_POST['name'] ?? '');
    $size = sanitize_input($_POST['size'] ?? 'M');
    $price = (float) ($_POST['price'] ?? 0);
    $stock = to_int($_POST['stock'] ?? 0, -1);

    // Keep typed values for user-friendly validation feedback.
    set_old(['name' => $name, 'size' => $size, 'price' => (string) $price, 'stock' => (string) $stock]);

    // Validate product fields.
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
        redirect('admin/product_create.php');
    }

    $uploadedImagePath = null;
    try {
        $pdo->beginTransaction();

        // Save valid product to database.
        $stmt = $pdo->prepare('INSERT INTO products (name, size, price, stock) VALUES (:name, :size, :price, :stock)');
        $stmt->execute([
            'name' => $name,
            'size' => $size,
            'price' => $price,
            'stock' => $stock,
        ]);

        $productId = (int) $pdo->lastInsertId();
        if ($imagesEnabled) {
            $uploadedImagePath = upload_product_image($_FILES['image'] ?? []);
        }

        if ($imagesEnabled && $uploadedImagePath !== null) {
            $imageStmt = $pdo->prepare('INSERT INTO product_images (product_id, image_path) VALUES (:product_id, :image_path)');
            $imageStmt->execute([
                'product_id' => $productId,
                'image_path' => $uploadedImagePath,
            ]);
        }

        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        if ($uploadedImagePath !== null) {
            delete_product_image_file($uploadedImagePath);
        }

        set_flash('error', 'Unable to save clothing item. Please try again.');
        error_log('Product create error: ' . $exception->getMessage());
        redirect('admin/product_create.php');
    }

    // Notify and return to products list.
    clear_old();
    set_flash('success', 'Clothing item added successfully.');
    redirect('admin/products.php');
}

render_header('Add Clothing Item', 'admin/products.php');
?>
<section class="card form-card">
    <h3>Add New Clothing Item</h3>
    <form method="post" action="<?= e(url('admin/product_create.php')) ?>" enctype="multipart/form-data">
        <?= csrf_field() ?>
        <label for="name">Clothing Item Name</label>
        <input type="text" id="name" name="name" value="<?= old('name') ?>" maxlength="120" required>

        <label for="size">Size</label>
        <select id="size" name="size" required>
            <?php foreach (PRODUCT_SIZES as $s): ?>
                <option value="<?= e($s) ?>" <?= old('size', 'M') === $s ? 'selected' : '' ?>><?= e($s) ?></option>
            <?php endforeach; ?>
        </select>

        <label for="price">Price</label>
        <input type="number" id="price" name="price" step="0.01" min="0" value="<?= old('price', '0.00') ?>" required>

        <label for="stock">Stock</label>
        <input type="number" id="stock" name="stock" min="0" value="<?= old('stock', '0') ?>" required>

        <label for="image">Product Image (JPG/PNG/WEBP, max <?= e($serverUploadLimit) ?> server limit)</label>
        <input type="file" id="image" name="image" accept="image/jpeg,image/png,image/webp" <?= $imagesEnabled ? '' : 'disabled' ?>>
        <?php if (!$imagesEnabled): ?>
            <p class="muted">Image upload is temporarily disabled (table setup needed).</p>
        <?php endif; ?>

        <div class="form-actions">
            <button type="submit" class="btn btn-primary">Save</button>
            <a class="btn btn-secondary" href="<?= e(url('admin/products.php')) ?>">Cancel</a>
        </div>
    </form>
</section>
<?php render_footer(); ?>
