<?php
require_once __DIR__ . '/core/bootstrap.php';

// Already logged in? Redirect based on role.
if (Auth::isLoggedIn()) {
    if ($_SESSION['role'] === 'super_admin') {
        header('Location: admin/dashboard.php');
    } else {
        header('Location: manager/dashboard.php');
    }
    exit;
}

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_verify($_POST['csrf_token'] ?? null)) {
        $error = __('Your session expired. Please try again.');
    } else {
        $email    = trim($_POST['email'] ?? '');
        $password = $_POST['password'] ?? '';
        $remember = true; // Always persist login session for BMS users

        if ($email === '' || $password === '') {
            $error = __('Please enter both email and password.');
        } else {
            $auth = new Auth(Database::getConnection());
            $user = $auth->attemptLogin($email, $password, null, $remember);

            if ($user) {
                if ($user['role'] === 'super_admin') {
                    header('Location: admin/dashboard.php');
                } else {
                    header('Location: manager/dashboard.php');
                }
                exit;
            }

            $error = __('Invalid email or password.');
        }
    }
}
?>
<!DOCTYPE html>
<html lang="<?= current_lang() ?>" dir="<?= lang_dir() ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= e(__('Sign In')) ?> | <?= htmlspecialchars(__(APP_NAME)) ?></title>
    
    <!-- Favicon -->
    <link rel="icon" type="image/svg+xml" href="/assets/images/favicon.svg">
    <link rel="icon" type="image/png" sizes="64x64" href="/assets/images/favicon.png">
    <link rel="shortcut icon" href="/favicon.ico">
    <link rel="apple-touch-icon" href="/assets/images/favicon.png">

    <?php if (is_rtl()): ?>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Cairo:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <?php endif; ?>
    <link rel="stylesheet" href="assets/css/auth.css?v=<?= filemtime(__DIR__ . '/assets/css/auth.css') ?>">
</head>
<body class="<?= is_rtl() ? 'rtl' : 'ltr' ?>">
    <div class="auth-wrapper">
        <div class="auth-lang-switcher">
            <?php $nextLang = is_rtl() ? 'en' : 'ar'; ?>
            <a href="<?= e(lang_switch_url($nextLang)) ?>" class="lang-toggle" title="<?= e(__('Switch language')) ?>">
                <svg xmlns="http://www.w3.org/2000/svg" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"></circle><line x1="2" y1="12" x2="22" y2="12"></line><path d="M12 2a15.3 15.3 0 0 1 4 10 15.3 15.3 0 0 1-4 10 15.3 15.3 0 0 1-4-10 15.3 15.3 0 0 1 4-10z"></path></svg>
                <span><?= is_rtl() ? 'English' : 'العربية' ?></span>
            </a>
        </div>
        <div class="auth-card">
            <div class="auth-header">
                <h1><?= e(__('Sign In')) ?></h1>
                <p><?= e(__('Sign in to continue to :app', [':app' => __(APP_NAME)])) ?></p>
            </div>

            <?php if ($error): ?>
                <div class="alert alert-error"><?= htmlspecialchars($error) ?></div>
            <?php endif; ?>

            <form method="POST" action="login.php" novalidate>
                <input type="hidden" name="csrf_token" value="<?= csrf_token() ?>">

                <div class="form-group">
                    <label for="email"><?= e(__('Email Address')) ?></label>
                    <input type="email" id="email" name="email" required autofocus
                           value="<?= htmlspecialchars($_POST['email'] ?? '') ?>">
                </div>

                <div class="form-group">
                    <label for="password"><?= e(__('Password')) ?></label>
                    <div class="password-wrapper">
                        <input type="password" id="password" name="password" required>
                        <button type="button" class="password-toggle" id="togglePassword" aria-label="<?= e(__('Toggle password visibility')) ?>">
                            <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="feather feather-eye">
                                <path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path>
                                <circle cx="12" cy="12" r="3"></circle>
                            </svg>
                        </button>
                    </div>
                </div>

                <div class="form-group form-options">
                    <label class="checkbox-label" for="remember">
                        <input type="checkbox" id="remember" name="remember" value="1" <?= (!isset($_POST['email']) || !empty($_POST['remember'])) ? 'checked' : '' ?>>
                        <span><?= e(__('Remember me on this device')) ?></span>
                    </label>
                </div>

                <button type="submit" class="btn-primary"><?= e(__('Sign In')) ?></button>
            </form>

            <div class="auth-footer">
                <?= htmlspecialchars(__(APP_NAME)) ?>
            </div>
        </div>
    </div>
    
    <script>
        const togglePassword = document.getElementById('togglePassword');
        const password = document.getElementById('password');

        togglePassword.addEventListener('click', function (e) {
            // toggle the type attribute
            const type = password.getAttribute('type') === 'password' ? 'text' : 'password';
            password.setAttribute('type', type);
            
            // toggle the eye / eye-off icon
            if (type === 'text') {
                this.innerHTML = '<svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="feather feather-eye-off"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"></path><line x1="1" y1="1" x2="23" y2="23"></line></svg>';
            } else {
                this.innerHTML = '<svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="feather feather-eye"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path><circle cx="12" cy="12" r="3"></circle></svg>';
            }
        });
    </script>
</body>
</html>
