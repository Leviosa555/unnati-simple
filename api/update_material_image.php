<?php
/**
 * API: Update Material Image
 * Allows uploading or updating a material swatch image directly from the materials inventory
 */
require_once dirname(__DIR__) . '/config/config.php';
require_once dirname(__DIR__) . '/includes/auth.php';
require_once dirname(__DIR__) . '/includes/functions.php';

header('Content-Type: application/json');
requireAdmin();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonError('Method not allowed', 405);
}

validateCSRF();

$productId = (int)($_POST['product_id'] ?? 0);
if ($productId <= 0) {
    jsonError('Invalid product ID');
}

$product = db()->fetchOne("SELECT id, name, image FROM products WHERE id = ?", [$productId]);
if (!$product) {
    jsonError('Product / Material not found');
}

if (empty($_FILES['image']['name'])) {
    jsonError('Please select an image file to upload.');
}

$uploaded = uploadImage($_FILES['image'], UPLOAD_PATH . 'products/', 'mat_');
if (!$uploaded) {
    jsonError('Failed to upload image. Please verify file type (JPG, PNG, WebP) and size (max 5MB).');
}

// Update products table
db()->execute("UPDATE products SET image = ? WHERE id = ?", [$uploaded, $productId]);

logActivity("Updated image for material: {$product['name']}", 'products', $productId, 'product');

$imageUrl = APP_URL . '/uploads/products/' . $uploaded;

jsonSuccess([
    'product_id' => $productId,
    'image'      => $uploaded,
    'image_url'  => $imageUrl
], 'Material image updated successfully!');
