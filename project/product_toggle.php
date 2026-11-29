<?php
// ==========================================================
// product_toggle.php
// Activates or deactivates a product. Products are never deleted,
// so the history of batches made always stays intact.
// ==========================================================
require __DIR__ . '/includes/auth.php';
require_login();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('products.php');
}
csrf_check();

$id     = (int) ($_POST['id'] ?? 0);
$action = $_POST['action'] ?? '';

if ($id <= 0 || !in_array($action, ['activate', 'deactivate'], true)) {
    flash_set('danger', 'Invalid request.');
    redirect('products.php');
}

$pdo  = db();
$stmt = $pdo->prepare('SELECT name FROM products WHERE id = ?');
$stmt->execute([$id]);
$name = $stmt->fetchColumn();

if ($name === false) {
    flash_set('danger', 'That product was not found.');
    redirect('products.php');
}

$active = $action === 'activate' ? 1 : 0;
$stmt   = $pdo->prepare('UPDATE products SET is_active = ? WHERE id = ?');
$stmt->execute([$active, $id]);

audit('product_' . $action, ucfirst($action) . 'd product #' . $id . ': ' . $name);
flash_set('success', $name . ($active ? ' is active again.' : ' was deactivated. Its history is kept.'));
redirect('products.php');
