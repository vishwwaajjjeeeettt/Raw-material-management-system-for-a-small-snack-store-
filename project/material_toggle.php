<?php
// ==========================================================
// material_toggle.php
// Activates or deactivates a material. Materials are never deleted,
// so their purchase and stock history always stays intact.
// ==========================================================
require __DIR__ . '/includes/auth.php';
require_login();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('inventory.php');
}
csrf_check();

$id     = (int) ($_POST['id'] ?? 0);
$action = $_POST['action'] ?? '';

if ($id <= 0 || !in_array($action, ['activate', 'deactivate'], true)) {
    flash_set('danger', 'Invalid request.');
    redirect('inventory.php');
}

$pdo  = db();
$stmt = $pdo->prepare('SELECT name FROM materials WHERE id = ?');
$stmt->execute([$id]);
$name = $stmt->fetchColumn();

if ($name === false) {
    flash_set('danger', 'That material was not found.');
    redirect('inventory.php');
}

$active = $action === 'activate' ? 1 : 0;
$stmt   = $pdo->prepare('UPDATE materials SET is_active = ? WHERE id = ?');
$stmt->execute([$active, $id]);

audit('material_' . $action, ucfirst($action) . 'd material #' . $id . ': ' . $name);
flash_set('success', $name . ($active ? ' is active again.' : ' was deactivated. Its history is kept.'));
redirect('inventory.php');
