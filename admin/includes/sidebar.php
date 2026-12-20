<?php
/**
 * admin/includes/sidebar.php
 * Fixed navigation sidebar.
 */
$currentPage = basename($_SERVER['PHP_SELF']);
?>
<aside class="sidebar" id="sidebar">
    <div class="sidebar-header">
        <a href="dashboard.php" class="sidebar-brand">
            <span class="brand-short" style="display:none; font-weight:800; font-size:18px; color:var(--primary);">SL</span>
            <span class="brand-full"><?= is_rtl() ? e(__('Sheera Lateen')) : '<span>S</span>heera Lateen' ?></span>
        </a>
    </div>

    <nav class="sidebar-nav">
        <a href="dashboard.php" class="nav-item <?= $currentPage === 'dashboard.php' ? 'active' : '' ?>" title="<?= e(__('Dashboard')) ?>">
            <i class="fa-solid fa-house"></i> <span><?= e(__('Dashboard')) ?></span>
        </a>
        <a href="orders.php" class="nav-item <?= $currentPage === 'orders.php' ? 'active' : '' ?>" title="<?= e(__('Orders')) ?>">
            <i class="fa-solid fa-box"></i> <span><?= e(__('Orders')) ?></span>
        </a>
        <a href="inventory.php" class="nav-item <?= $currentPage === 'inventory.php' ? 'active' : '' ?>" title="<?= e(__('Inventory')) ?>">
            <i class="fa-solid fa-boxes-stacked"></i> <span><?= e(__('Inventory')) ?></span>
        </a>
        <a href="branches.php" class="nav-item <?= $currentPage === 'branches.php' ? 'active' : '' ?>" title="<?= e(__('Branches')) ?>">
            <i class="fa-solid fa-store"></i> <span><?= e(__('Branches')) ?></span>
        </a>
        <a href="managers.php" class="nav-item <?= $currentPage === 'managers.php' ? 'active' : '' ?>" title="<?= e(__('Managers')) ?>">
            <i class="fa-solid fa-users"></i> <span><?= e(__('Managers')) ?></span>
        </a>
        <a href="reports.php" class="nav-item <?= $currentPage === 'reports.php' ? 'active' : '' ?>" title="<?= e(__('Reports')) ?>">
            <i class="fa-solid fa-chart-line"></i> <span><?= e(__('Reports')) ?></span>
        </a>
        <a href="activity.php" class="nav-item <?= $currentPage === 'activity.php' ? 'active' : '' ?>" title="<?= e(__('Activity Log')) ?>">
            <i class="fa-solid fa-clock-rotate-left"></i> <span><?= e(__('Activity Log')) ?></span>
        </a>
    </nav>

    <div class="sidebar-footer">
        <a href="logout.php" class="sidebar-logout" title="<?= e(__('Logout')) ?>">
            <i class="fa-solid fa-arrow-right-from-bracket"></i> <span><?= e(__('Logout')) ?></span>
        </a>
    </div>
</aside>

