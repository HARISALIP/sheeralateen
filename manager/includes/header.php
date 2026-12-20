<?php
/**
 * admin/includes/header.php
 * Sets up the HTML head, CSS, and opens the main layout wrappers.
 */
?>
<!DOCTYPE html>
<html lang="<?= current_lang() ?>" dir="<?= lang_dir() ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= isset($pageTitle) ? htmlspecialchars(__($pageTitle)) . ' | ' : '' ?><?= htmlspecialchars(__(APP_NAME)) ?> <?= htmlspecialchars(__('Manager')) ?></title>
    
    <!-- Favicon -->
    <link rel="icon" type="image/svg+xml" href="/assets/images/favicon.svg">
    <link rel="icon" type="image/png" sizes="64x64" href="/assets/images/favicon.png">
    <link rel="shortcut icon" href="/favicon.ico">
    <link rel="apple-touch-icon" href="/assets/images/favicon.png">

    <!-- Fonts and Icons -->
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <?php if (is_rtl()): ?>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Cairo:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <?php endif; ?>
    
    <!-- Admin CSS -->
    <link rel="stylesheet" href="../assets/css/admin.css?v=<?= filemtime(__DIR__ . '/../../assets/css/admin.css') ?>">

    <script>
        window.SHEERA_I18N = <?= json_encode(js_i18n_strings(), JSON_UNESCAPED_UNICODE) ?>;
        if (localStorage.getItem('sidebar_collapsed') === '1' && window.innerWidth > 768) {
            document.documentElement.classList.add('sidebar-collapsed');
        }
    </script>
</head>
<body class="<?= is_rtl() ? 'rtl' : 'ltr' ?>">
    <div class="admin-layout">
