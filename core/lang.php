<?php
/**
 * core/lang.php
 * ---------------------------------------------------------
 * Lightweight bilingual i18n helper (Arabic default / English).
 * Persists user preference in session + 1-year cookie.
 */

if (!defined('DEFAULT_LANG')) {
    define('DEFAULT_LANG', 'ar');
}

// Handle language switch query parameter on normal GET page requests
if (
    php_sapi_name() !== 'cli'
    && isset($_GET['lang'])
    && in_array($_GET['lang'], ['ar', 'en'], true)
) {
    $requestedLang = $_GET['lang'];
    $_SESSION['lang'] = $requestedLang;

    if (!headers_sent()) {
        setcookie('sheera_lang', $requestedLang, [
            'expires'  => time() + (365 * 86400),
            'path'     => '/',
            'secure'   => isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }

    // Redirect on GET page loads (skip API / webhooks / cron) to keep URLs clean
    $script = str_replace('\\', '/', $_SERVER['SCRIPT_NAME'] ?? '');
    $isPage = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET'
        && strpos($script, '/api/') === false
        && strpos($script, '/webhooks/') === false
        && strpos($script, '_cron.php') === false;

    if ($isPage && !headers_sent()) {
        $params = $_GET;
        unset($params['lang']);
        $base = strtok($_SERVER['REQUEST_URI'] ?? '/', '?') ?: '/';
        $target = $base . ($params ? '?' . http_build_query($params) : '');
        header('Location: ' . $target);
        exit;
    }
}

/**
 * Active UI language ('ar' or 'en'). Defaults to Arabic.
 */
function current_lang(): string
{
    if (!empty($_SESSION['lang']) && in_array($_SESSION['lang'], ['ar', 'en'], true)) {
        return $_SESSION['lang'];
    }
    if (!empty($_COOKIE['sheera_lang']) && in_array($_COOKIE['sheera_lang'], ['ar', 'en'], true)) {
        $_SESSION['lang'] = $_COOKIE['sheera_lang'];
        return $_COOKIE['sheera_lang'];
    }
    return DEFAULT_LANG;
}

function is_rtl(): bool
{
    return current_lang() === 'ar';
}

function lang_dir(): string
{
    return is_rtl() ? 'rtl' : 'ltr';
}

/**
 * Load Arabic dictionary once per request.
 */
function _lang_dictionary_ar(): array
{
    static $dict = null;
    if ($dict === null) {
        $file = __DIR__ . '/lang/ar.php';
        $dict = is_file($file) ? require $file : [];
    }
    return $dict;
}

/**
 * Translate an English UI string into the active language.
 * Falls back to the original English string if missing.
 */
function __(string $key, array $replace = []): string
{
    $text = $key;
    if (current_lang() === 'ar') {
        $dict = _lang_dictionary_ar();
        if (array_key_exists($key, $dict)) {
            $text = $dict[$key];
        }
    }
    if ($replace) {
        $text = strtr($text, $replace);
    }
    return $text;
}

/**
 * Build a URL on the current page that switches to the target language.
 */
function lang_switch_url(string $target): string
{
    $target = in_array($target, ['ar', 'en'], true) ? $target : DEFAULT_LANG;
    $params = $_GET;
    $params['lang'] = $target;
    $base = strtok($_SERVER['REQUEST_URI'] ?? '/', '?') ?: '/';
    return $base . '?' . http_build_query($params);
}

/**
 * Translate database enum statuses, roles, and payment states for display.
 */
function translate_status(?string $status): string
{
    if ($status === null || $status === '') {
        return '';
    }
    if (current_lang() !== 'ar') {
        return $status;
    }

    static $map = [
        // Order statuses
        'New'              => 'جديد',
        'Assigned'         => 'مُعيَّن',
        'Accepted'         => 'مقبول',
        'Preparing'        => 'قيد التحضير',
        'Ready'            => 'جاهز',
        'Out For Delivery' => 'خارج للتوصيل',
        'Delivered'        => 'تم التوصيل',
        'Cancelled'        => 'ملغي',
        'Canceled'         => 'ملغي',
        'Returned'         => 'مرتجع',
        // Payment statuses
        'pending'          => 'قيد الانتظار',
        'paid'             => 'مدفوع',
        'failed'           => 'فشل',
        'refunded'         => 'مسترد',
        'partially_refunded' => 'مسترد جزئياً',
        'voided'           => 'ملغي',
        'authorized'       => 'مصرح به',
        // Fulfillment statuses
        'unfulfilled'      => 'غير منفذ',
        'fulfilled'        => 'منفذ',
        'partial'          => 'جزئي',
        // Entity statuses
        'active'           => 'نشط',
        'inactive'         => 'غير نشط',
        'Active'           => 'نشط',
        'Inactive'         => 'غير نشط',
        // Roles
        'super_admin'      => 'المدير العام',
        'branch_manager'   => 'مدير الفرع',
        // Sync statuses
        'synced'           => 'متزامن',
        'waiting'          => 'في الانتظار',
        'local_only'       => 'محلي فقط',
        'Healthy'          => 'سليم',
        'Warning'          => 'تحذير',
        'Error'            => 'خطأ',
        // Leajlak statuses
        'Order Accept'            => 'تم قبول الطلب',
        'Start Ride'              => 'بدء الرحلة',
        'Reached shop'            => 'وصل للفرع',
        'Order Picked'            => 'تم استلام الطلب',
        'Shipped'                 => 'تم الشحن',
        'Reached Destination'     => 'وصل للوجهة',
        'Re Route'                => 'إعادة توجيه',
        'Cancel Request Accepted' => 'تم قبول الإلغاء',
        'Return To Foryou'        => 'مرتجع لشركة التوصيل',
        'Return To Client'        => 'مرتجع للعميل',
        'Client Return Accepted'  => 'تم قبول المرتجع',
        // Inventory adjustment types
        'set'              => 'تعيين',
        'add'              => 'إضافة',
        'deduct'           => 'خصم',
        'in_stock'         => 'متوفر',
        'low_stock'        => 'مخزون منخفض',
        'out_of_stock'     => 'نفد المخزون',
        'Yes'              => 'نعم',
        'No'               => 'لا',
        'All'              => 'الكل',
        'System'           => 'النظام',
        'Unknown'          => 'غير معروف',
    ];

    if (isset($map[$status])) {
        return $map[$status];
    }
    $lower = strtolower($status);
    foreach ($map as $k => $v) {
        if (strtolower($k) === $lower) {
            return $v;
        }
    }
    return $status;
}

/**
 * Localized strings exported to frontend JS (order-notifications.js).
 */
function js_i18n_strings(): array
{
    $isAr = is_rtl();
    return [
        'lang'                    => current_lang(),
        'dir'                     => lang_dir(),
        'silence_sound'           => $isAr ? 'إيقاف الصوت' : 'Silence Sound',
        'silence_sound_30s'       => $isAr ? 'إيقاف الصوت (30ث)' : 'Silence Sound (30s)',
        'silenced'                => $isAr ? 'تم الكتم' : 'Silenced',
        'new_order_label'         => $isAr ? 'طلب جديد:' : 'NEW ORDER:',
        'new_order_prefix'        => $isAr ? '🔔 طلب جديد ' : '🔔 New Order ',
        'view'                    => $isAr ? 'عرض' : 'View',
        'refresh_list'            => $isAr ? 'تحديث القائمة' : 'Refresh List',
        'reminder_label'          => $isAr ? 'تذكير:' : 'REMINDER:',
        'order_word'              => $isAr ? 'طلب' : 'Order',
        'still_new_unaccepted'    => $isAr ? 'لا يزال <strong>جديداً وبانتظار القبول</strong>' : 'is still <strong>New & Unaccepted</strong>',
        'min_ago'                 => $isAr ? 'دقيقة مضت' : 'min ago',
        'waiting'                 => $isAr ? 'قيد الانتظار' : 'waiting',
        'view_and_accept'         => $isAr ? 'عرض وقبول' : 'View & Accept',
        'snooze_2m'               => $isAr ? '💤 تأجيل 2 د' : '💤 Snooze 2m',
        'snoozed_toast'           => $isAr ? '💤 تم تأجيل التذكير للطلب :num لمدة دقيقتين.' : '💤 Reminder for :num snoozed for 2 minutes.',
        'alerts_active_title'     => $isAr ? 'التنبيهات نشطة! اضغط لاختبار صوت التنبيه والإشعارات.' : 'Alerts active! Click to test 30s sound & desktop notification.',
        'alerts_enable_title'     => $isAr ? 'اضغط لتفعيل الإشعارات وصوت التنبيه لمدة 30 ثانية' : 'Click to allow notifications & 30s sound alerts',
        'alerts_enabled_heading'  => $isAr ? '🔔 تم تفعيل التنبيهات!' : '🔔 Alerts Enabled!',
        'alerts_enabled_body'     => $isAr ? 'تم تفعيل صوت التنبيه (30 ثانية) وإشعارات سطح المكتب للطلبات الجديدة والتذكيرات.' : '30-second sound and desktop alerts are active for new orders & reminders.',
        'alerts_enabled_toast'    => $isAr ? 'تم تفعيل الإشعارات وصوت التنبيه!' : 'Notifications & 30s sound alerts enabled!',
        'permission_denied_toast' => $isAr ? 'تم رفض الإذن. سيعمل صوت التنبيه داخل الصفحة فقط.' : 'Permission denied. Only in-page 30s sound alerts will play.',
        'sound_silenced_toast'    => $isAr ? 'تم إيقاف صوت التنبيه.' : 'Sound alert silenced.',
        'test_heading'            => $isAr ? '🔔 إشعار تجريبي' : '🔔 Test Notification',
        'test_body'               => $isAr ? 'صوت التنبيه (30 ثانية) وإشعارات سطح المكتب تعمل بنجاح.' : '30-second sound and desktop alerts are working correctly.',
        'test_toast'              => $isAr ? 'جاري تشغيل نغمة الاختبار! اضغط على الجرس لإيقافها.' : 'Test ringing! Click the bell again to stop.',
        'branch_prefix'           => $isAr ? 'الفرع: ' : 'Branch: ',
        'amount_prefix'           => $isAr ? 'المبلغ: ' : 'Amount: ',
        'customer_prefix'         => $isAr ? 'العميل: ' : 'Customer: ',
        'reminder_title'          => $isAr ? '⚠️ تذكير: الطلب :num لا يزال معلقاً!' : '⚠️ REMINDER: Order :num is still pending!',
        'reminder_body_wait'      => $isAr ? 'بانتظار الإجراء منذ :min دقيقة. يرجى القبول والبدء بالتحضير!' : 'Waiting for :min minutes. Please accept and prepare!',
        'reminder_toast'          => $isAr ? '⚠️ تذكير: الطلب :num لا يزال بانتظار القبول!' : '⚠️ Reminder: Order :num still pending acceptance!',
        'session_expired'         => $isAr ? '⚠️ انتهت صلاحية الجلسة. تم إيقاف إشعارات الطلبات مؤقتاً.' : '⚠️ Session expired. Order notifications are paused.',
        'sign_back_in'            => $isAr ? 'تسجيل الدخول مجدداً' : 'Sign Back In',
    ];
}
