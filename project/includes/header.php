<?php
// ==========================================================
// includes/header.php
// Top of every logged-in page: <head>, sidebar, and the start of the content area.
// The page must set $pageTitle and $activePage BEFORE including this file.
// ==========================================================

// Menu groups. 'built' = false shows the item greyed out until that stage is finished.
$menuGroups = [
    ['label' => null, 'items' => [
        ['key' => 'dashboard',   'label' => 'Dashboard',            'icon' => 'bi-speedometer2',      'file' => 'index.php',        'built' => true],
    ]],
    ['label' => 'Daily work', 'items' => [
        ['key' => 'purchases',   'label' => 'Purchases',            'icon' => 'bi-cart-plus',         'file' => 'purchases.php',    'built' => true],
        ['key' => 'consumption', 'label' => 'Wastage and usage',    'icon' => 'bi-arrow-down-circle', 'file' => 'consumption.php',  'built' => true],
        ['key' => 'production',  'label' => 'Make a batch',         'icon' => 'bi-fire',              'file' => 'production.php',   'built' => true],
    ]],
    ['label' => 'Shop', 'items' => [
        ['key' => 'inventory',   'label' => 'Inventory',            'icon' => 'bi-box-seam',          'file' => 'inventory.php',    'built' => true],
        ['key' => 'products',    'label' => 'Products and Recipes', 'icon' => 'bi-journal-text',      'file' => 'products.php',     'built' => true],
        ['key' => 'suppliers',   'label' => 'Suppliers',            'icon' => 'bi-truck',             'file' => 'suppliers.php',    'built' => true],
    ]],
    ['label' => 'Insights', 'items' => [
        ['key' => 'reports',     'label' => 'Reports',              'icon' => 'bi-bar-chart-line',    'file' => 'reports.php',      'built' => true],
        ['key' => 'settings',    'label' => 'Settings',             'icon' => 'bi-gear',              'file' => 'settings.php',     'built' => true],
    ]],
];

// Small alert numbers shown in the sidebar (never allowed to break a page)
$lowCount = 0;
$notCountedToday = false;
try {
    $lowCount = (int) db()->query(
        'SELECT COUNT(*) FROM materials WHERE is_active = 1 AND min_stock > 0 AND current_stock < min_stock'
    )->fetchColumn();
    $hasMaterials = (int) db()->query('SELECT COUNT(*) FROM materials WHERE is_active = 1')->fetchColumn() > 0;
    $lastCount    = db()->query("SELECT MAX(created_at) FROM audit_log WHERE action = 'stock_count'")->fetchColumn();
    $notCountedToday = $hasMaterials && !($lastCount && date('Y-m-d', strtotime($lastCount)) === date('Y-m-d'));
} catch (Throwable $ex) {
    // tables missing: show no badges
}
$bigText = setting('text_size', 'normal') === 'large';

$flash    = flash_get();
$userName = (string) ($_SESSION['user_name'] ?? '');
$initial  = mb_strtoupper(mb_substr($userName !== '' ? $userName : '?', 0, 1));
?>
<!DOCTYPE html>
<html lang="en"<?= $bigText ? ' class="text-large"' : '' ?>>
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= e($pageTitle ?? 'Page') ?> - <?= e(shop_name()) ?></title>
  <?= asset_head() ?>
</head>
<body>

<!-- Phone top bar (the sidebar opens from here on small screens) -->
<header class="topbar">
  <span class="brand"><span class="brand-mark"><i class="bi bi-basket2-fill"></i></span> <?= e(shop_name()) ?></span>
  <button class="btn btn-outline-light btn-sm ms-auto me-2" type="button" data-theme-toggle aria-label="Switch light or dark mode">
    <i class="bi bi-moon-stars-fill theme-icon"></i>
  </button>
  <button class="btn btn-outline-light btn-sm" type="button" data-bs-toggle="collapse"
          data-bs-target="#sidebar" aria-controls="sidebar" aria-label="Open menu">
    <i class="bi bi-list fs-5"></i>
  </button>
</header>

<div class="app-layout">

  <!-- ===== Sidebar ===== -->
  <nav class="sidebar collapse" id="sidebar">
    <div class="sidebar-brand">
      <span class="brand-mark"><i class="bi bi-basket2-fill"></i></span>
      <span><?= e(shop_name()) ?></span>
    </div>

    <div class="sidebar-cta">
      <a href="<?= e(url('stock_update.php')) ?>" class="btn btn-warning w-100">
        <i class="bi bi-pencil-square"></i> Update today's stock
        <?php if ($notCountedToday): ?><span class="cta-dot" title="Not updated today"></span><?php endif; ?>
      </a>
    </div>

    <ul class="nav flex-column sidebar-menu">
      <?php foreach ($menuGroups as $group): ?>
        <?php if ($group['label']): ?>
          <li class="nav-label"><?= e($group['label']) ?></li>
        <?php endif; ?>
        <?php foreach ($group['items'] as $item): ?>
          <li class="nav-item">
            <?php if ($item['built']): ?>
              <a class="nav-link <?= ($activePage ?? '') === $item['key'] ? 'active' : '' ?>"
                 href="<?= e(url($item['file'])) ?>">
                <i class="bi <?= e($item['icon']) ?>"></i> <?= e($item['label']) ?>
                <?php if ($item['key'] === 'inventory' && $lowCount > 0): ?>
                  <span class="badge text-bg-danger ms-auto" title="Items running low"><?= $lowCount ?></span>
                <?php endif; ?>
              </a>
            <?php else: ?>
              <span class="nav-link disabled">
                <i class="bi <?= e($item['icon']) ?>"></i> <?= e($item['label']) ?>
                <span class="badge text-bg-secondary ms-auto">Soon</span>
              </span>
            <?php endif; ?>
          </li>
        <?php endforeach; ?>
      <?php endforeach; ?>
    </ul>

    <div class="sidebar-footer">
      <div class="user-chip">
        <span class="avatar"><?= e($initial) ?></span>
        <span><?= e($userName) ?></span>
      </div>
      <button type="button" class="btn btn-outline-light btn-sm w-100 mb-2" data-theme-toggle>
        <i class="bi bi-moon-stars-fill theme-icon"></i> <span class="theme-label">Dark mode</span>
      </button>
      <form method="post" action="<?= e(url('logout.php')) ?>">
        <?= csrf_field() ?>
        <button type="submit" class="btn btn-outline-light btn-sm w-100">
          <i class="bi bi-box-arrow-left"></i> Log out
        </button>
      </form>
    </div>
  </nav>

  <!-- ===== Main content ===== -->
  <main class="content">
    <div class="page-head">
      <h1><?= e($pageTitle ?? '') ?></h1>
      <span class="today"><i class="bi bi-calendar3"></i> <?= e(date('l, d M Y')) ?></span>
    </div>

    <?php if ($flash): ?>
      <div class="alert alert-<?= e($flash['type']) ?> alert-dismissible fade show" role="alert">
        <?= e($flash['msg']) ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
      </div>
    <?php endif; ?>

