<?php
declare(strict_types=1);

// Purpose: Admin product delete endpoint with safety/error handling.

require_once __DIR__ . '/../includes/init.php';

// Restrict delete endpoint to admins.
require_admin();
$imagesEnabled = has_product_images_table($pdo);

// Enforce POST-only request for delete action.
if (!is_post()) {
    redirect('admin/products.php');
}

// Validate target product ID.
$id = to_int($_POST['id'] ?? 0);
if ($id <= 0) {
    set_flash('error', 'Invalid product ID.');
    redirect('admin/products.php');
}

try {
    $imagePath = '';
    if ($imagesEnabled) {
        $imageStmt = $pdo->prepare('SELECT image_path FROM product_images WHERE product_id = :id LIMIT 1');
        $imageStmt->execute(['id' => $id]);
        $imagePath = (string) ($imageStmt->fetchColumn() ?: '');
    }

    // Execute delete query.
    $stmt = $pdo->prepare('DELETE FROM products WHERE id = :id');
    $stmt->execute(['id' => $id]);

    if ($stmt->rowCount() === 0) {
        set_flash('error', 'Product not found or already deleted.');
    } else {
        if ($imagePath !== '') {
            delete_product_image_file($imagePath);
        }
        set_flash('success', 'Product deleted successfully.');
    }
} catch (PDOException $exception) {
    // Handle constraint errors (for linked sale records, etc.).
    set_flash('error', 'Unable to delete product. It may be linked to existing records.');
}

// Return to product listing.
redirect('admin/products.php');

