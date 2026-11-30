<?php
/**
 * database/fix_existing_order_timestamps.php
 * ---------------------------------------------------------
 * Connects to Shopify API and corrects created_at timestamps for all
 * existing orders in the database to exact Asia/Riyadh (Jeddah local time).
 */
require_once __DIR__ . '/../core/bootstrap.php';

$isCli = (php_sapi_name() === 'cli');
$secret = $_GET['secret'] ?? '';
if (!$isCli && $secret !== CRON_SECRET) {
    http_response_code(403);
    die("Forbidden\n");
}

header('Content-Type: text/plain; charset=utf-8');

$db = Database::getConnection();
$shopify = new ShopifyService($db);

echo "=== TIMEZONE DIAGNOSTIC ===\n";
echo "PHP Timezone: " . date_default_timezone_get() . "\n";
echo "PHP Time    : " . date('Y-m-d H:i:s') . "\n";

$tzInfo = $db->query("SELECT NOW() AS mysql_now, @@session.time_zone AS session_tz, @@global.time_zone AS global_tz")->fetch(PDO::FETCH_ASSOC);
echo "MySQL NOW() : " . ($tzInfo['mysql_now'] ?? 'unknown') . "\n";
echo "MySQL SessTZ: " . ($tzInfo['session_tz'] ?? 'unknown') . "\n";
echo "MySQL GlobTZ: " . ($tzInfo['global_tz'] ?? 'unknown') . "\n\n";

echo "=== LATEST 5 ACTIVITY LOGS ===\n";
$logs = $db->query("SELECT id, action, created_at FROM activity_logs ORDER BY id DESC LIMIT 5")->fetchAll(PDO::FETCH_ASSOC);
foreach ($logs as $l) {
    echo "Log #{$l['id']} ({$l['action']}): {$l['created_at']}\n";
}
echo "\n";

echo "=== CHECKING LATEST 100 SHOPIFY ORDERS ===\n";
$orders = $db->query("SELECT id, order_number, shopify_order_id, created_at FROM orders WHERE shopify_order_id IS NOT NULL AND deleted_at IS NULL ORDER BY id DESC LIMIT 100")->fetchAll(PDO::FETCH_ASSOC);
echo "Found " . count($orders) . " Shopify orders in database to inspect.\n";

$byShopifyId = [];
foreach ($orders as $o) {
    $byShopifyId[(string)$o['shopify_order_id']] = $o;
}

$upd = $db->prepare("UPDATE orders SET created_at = :cat WHERE id = :id");
$fixed = 0;
$checked = 0;
$latestShown = 0;

$chunks = array_chunk(array_keys($byShopifyId), 50);
foreach ($chunks as $chunk) {
    try {
        $resp = $shopify->getOrders([
            'ids' => implode(',', $chunk),
            'status' => 'any',
            'limit' => 50,
            'fields' => 'id,name,created_at'
        ]);
        $spOrders = $resp['orders'] ?? [];
        $spMap = [];
        foreach ($spOrders as $so) {
            $spMap[(string)$so['id']] = $so;
        }

        foreach ($chunk as $sid) {
            $o = $byShopifyId[$sid];
            $rawCreatedAt = $spMap[$sid]['created_at'] ?? null;
            if (!$rawCreatedAt) continue;

            $dt = new DateTime($rawCreatedAt);
            $dt->setTimezone(new DateTimeZone('Asia/Riyadh'));
            $jeddahTime = $dt->format('Y-m-d H:i:s');
            $checked++;

            if ($latestShown < 5) {
                echo "Sample {$o['order_number']}: DB={$o['created_at']} | Riyadh={$jeddahTime} | ShopifyRaw={$rawCreatedAt}\n";
                $latestShown++;
            }

            if ($jeddahTime !== $o['created_at']) {
                $upd->execute([':cat' => $jeddahTime, ':id' => $o['id']]);
                echo "[CORRECTED] Order {$o['order_number']}: {$o['created_at']} -> {$jeddahTime}\n";
                $fixed++;
            }
        }
    } catch (Exception $e) {
        echo "[BATCH ERROR] " . $e->getMessage() . "\n";
    }
}

save_setting($db, 'timezone', 'Asia/Riyadh');

echo "\nChecked $checked orders. Corrected $fixed order timestamps to Asia/Riyadh (UTC+3).\n";
echo "DONE!\n";
