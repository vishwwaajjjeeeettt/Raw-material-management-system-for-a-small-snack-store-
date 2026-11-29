<?php
// ==========================================================
// supplier_toggle.php
// Activates or deactivates a supplier. Suppliers are never deleted,
// so old purchases always keep their supplier name.
// ==========================================================
require __DIR__ . '/includes/auth.php';
require_login();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('suppliers.php');
}
csrf_check();

$id     = (int) ($_POST['id'] ?? 0);
$action = $_POST['action'] ?? '';

if ($id <= 0 || !in_array($action, ['activate', 'deactivate'], true)) {
    flash_set('danger', 'Invalid request.');
    redirect('suppliers.php');
}

$pdo  = db();
$stmt = $pdo->prepare('SELECT name FROM suppliers WHERE id = ?');
$stmt->execute([$id]);
$name = $stmt->fetchColumn();

if ($name === false) {
    flash_set('danger', 'That supplier was not found.');
    redirect('suppliers.php');
}

$active = $action === 'activate' ? 1 : 0;
$stmt   = $pdo->prepare('UPDATE suppliers SET is_active = ? WHERE id = ?');
$stmt->execute([$active, $id]);

audit('supplier_' . $action, ucfirst($action) . 'd supplier #' . $id . ': ' . $name);
flash_set('success', $name . ($active ? ' is active again.' : ' was deactivated. Its history is kept.'));
redirect('suppliers.php');
