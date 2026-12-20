<?php
/**
 * admin/includes/topbar.php
 * Horizontal top navigation bar — polished v2.
 */
?>
<div class="main-wrapper">
    <header class="topbar">
        <div class="topbar-left">
            <button class="menu-toggle" id="menuToggle" aria-label="<?= e(__('Toggle menu')) ?>">
                <i class="fa-solid fa-bars"></i>
            </button>
        </div>

        <div class="topbar-right">
            <?php $nextLang = is_rtl() ? 'en' : 'ar'; ?>
            <a href="<?= e(lang_switch_url($nextLang)) ?>" class="lang-toggle" title="<?= e(__('Switch language')) ?>" aria-label="<?= e(__('Switch language')) ?>">
                <i class="fa-solid fa-globe"></i>
                <span><?= is_rtl() ? 'EN' : 'عربي' ?></span>
            </a>

            <button class="topbar-icon" title="<?= e(__('Order Alerts & Sound')) ?>" id="btn-notifications" type="button" style="background: none; border: 1px solid var(--border-color, #e2e8f0); border-radius: 8px; width: 40px; height: 40px; display: inline-flex; align-items: center; justify-content: center; cursor: pointer; color: var(--text-color, #1e293b);">
                <i class="fa-solid fa-bell"></i>
            </button>

            <a href="profile.php" class="user-profile" id="link-profile">
                <div class="avatar">
                    <?= mb_strtoupper(mb_substr($_SESSION['name'] ?? 'M', 0, 1)) ?>
                </div>
                <div class="user-info">
                    <span class="user-name"><?= htmlspecialchars($_SESSION['name'] ?? __('Manager')) ?></span>
                    <span class="user-role"><?= e(__('Branch Manager')) ?></span>
                </div>
            </a>
        </div>
    </header>

    <main class="content">
