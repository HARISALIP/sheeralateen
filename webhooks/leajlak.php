<?php
error_reporting(0);
set_exception_handler(function($e) {
    http_response_code(500);
    error_log("webhooks/leajlak.php FATAL: " . $e->getMessage());
    echo "Internal Server Error";
});

$rawPayload = file_get_contents("php://input");
$headers = array_change_key_case(getallheaders(), CASE_LOWER);
$authHeader = isset($headers["authorization"]) ? trim($headers["authorization"]) : (isset($_SERVER["HTTP_AUTHORIZATION"]) ? trim($_SERVER["HTTP_AUTHORIZATION"]) : "");

require_once __DIR__ . "/../core/bootstrap.php";
$db = Database::getConnection();

$errorMessage = null;
$processed = 0;

try {
    do {
        $webhookSecret = get_setting($db, 'leajlak_webhook_secret', '');
        if ($webhookSecret === '') {
            $errorMessage = "Webhook secret not configured";
            http_response_code(500);
            break;
        }

        if (!hash_equals($webhookSecret, $authHeader)) {
            $errorMessage = "Authorization failed";
            http_response_code(401);
            break;
        }

        $payload = json_decode($rawPayload, true);
        if (!is_array($payload) || !isset($payload["id"], $payload["status"])) {
            $errorMessage = "Invalid JSON payload";
            break;
        }

        $shopifyOrderId = (string) $payload["id"];
        $leajlakStatus  = (string) $payload["status"];
        $dspOrderId     = isset($payload["dsp_order_id"]) ? (string) $payload["dsp_order_id"] : null;
        $captainName    = isset($payload["driver"]["name"]) ? (string) $payload["driver"]["name"] : null;
        $captainPhone   = isset($payload["driver"]["phone"]) ? (string) $payload["driver"]["phone"] : null;

        $statusMap = [
            "Order Accept"            => "Accepted",
            "Start Ride"              => "Accepted",
            "Reached shop"            => "Preparing",
            "Order Picked"            => "Preparing",
            "Shipped"                 => "Out For Delivery",
            "Reached Destination"     => "Out For Delivery",
            "Re Route"                => "Out For Delivery",
            "Delivered"               => "Delivered",
            "Cancel Request Accepted" => "Cancelled",
            "Canceled"                => "Cancelled",
            "Return To Foryou"        => "Returned",
            "Return To Client"        => "Returned",
            "Client Return Accepted"  => "Returned",
        ];

        $leajlakStatusMap = [];
        foreach ($statusMap as $k => $v) { $leajlakStatusMap[strtolower($k)] = $v; }
        
        if (!array_key_exists(strtolower($leajlakStatus), $leajlakStatusMap)) {
            $processed = 1;
            break;
        }

        $newLocalStatus = $leajlakStatusMap[strtolower($leajlakStatus)];

        $stmt = $db->prepare("SELECT id, shopify_order_id, order_number, current_status FROM orders WHERE (shopify_order_id = :sid OR order_number = :sid_on OR order_number LIKE :sid_like) AND deleted_at IS NULL LIMIT 1");
        $stmt->execute([":sid" => $shopifyOrderId, ":sid_on" => $shopifyOrderId, ":sid_like" => "%" . $shopifyOrderId . "%"]);
        $order = $stmt->fetch();

        if (!$order) {
            $errorMessage = "Order not found for Shopify ID: {$shopifyOrderId}";
            break;
        }

        $localOrderId       = (int) $order["id"];
        $realShopifyOrderId = !empty($order["shopify_order_id"]) ? (string) $order["shopify_order_id"] : null;
        $orderNumber        = (string) $order["order_number"];
        $currentStatus      = (string) $order["current_status"];

        $finalStatusUpdate = "";
        $paymentUpdate = "";
        if (in_array($newLocalStatus, ["Out For Delivery", "Delivered", "Cancelled", "Returned"]) || ($currentStatus === "Cancelled" && in_array($newLocalStatus, ["Accepted", "Preparing"]))) {
            $finalStatusUpdate = "current_status = :status,";
        }
        if ($newLocalStatus === "Delivered") {
            $paymentUpdate = "payment_status = 'paid',";
        }
        
        $stmtStr = "UPDATE orders SET $finalStatusUpdate $paymentUpdate leajlak_status = :lstatus, leajlak_order_id = COALESCE(:dorder_id, leajlak_order_id), leajlak_captain_name = COALESCE(:cname, leajlak_captain_name), leajlak_captain_phone = COALESCE(:cphone, leajlak_captain_phone), updated_at = NOW() WHERE id = :id";
        $params = [":lstatus" => $leajlakStatus, ":dorder_id" => $dspOrderId, ":cname" => $captainName, ":cphone" => $captainPhone, ":id" => $localOrderId];
        if ($finalStatusUpdate) { $params[":status"] = $newLocalStatus; }
        $db->prepare($stmtStr)->execute($params);

        $db->prepare("INSERT INTO order_status_history (order_id, old_status, new_status, changed_by, notes) VALUES (:oid, :old, :new, NULL, :notes)")->execute([
            ":oid"   => $localOrderId,
            ":old"   => $currentStatus,
            ":new"   => $newLocalStatus,
            ":notes" => "Leajlak webhook: " . $leajlakStatus . ($dspOrderId ? " (DSP order #{$dspOrderId})" : ""),
        ]);

        if ($realShopifyOrderId !== null) {
            $queue = new SyncQueue($db);
            $queue->enqueue("order", $localOrderId, $realShopifyOrderId, "push_status");
            if ($newLocalStatus === "Delivered") {
                $queue->enqueue("order", $localOrderId, $realShopifyOrderId, "push_payment");
            }
            try {
                $api  = new ShopifyService($db);
                $sync = new ShopifySyncService($db, $api, $queue);
                $sync->processQueue(5);
            } catch (Throwable $syncEx) {
                error_log("webhooks/leajlak.php sync error: " . $syncEx->getMessage());
            }
        }

        ActivityLogger::log(null, "leajlak_status_update", "Order {$orderNumber}: {$currentStatus} -> {$newLocalStatus}", null, $localOrderId);
        $processed = 1;
    } while (false);
} catch (Throwable $t) {
    $errorMessage = "FATAL EXCEPTION: " . $t->getMessage() . " at " . $t->getFile() . ":" . $t->getLine();
}

try {
    $db->prepare("INSERT INTO webhook_logs (topic, payload, processed, error_message, received_at) VALUES (:topic, :payload, :processed, :error, NOW())")->execute([
        ":topic"     => "leajlak/order_status",
        ":payload"   => $rawPayload ?: null,
        ":processed" => $processed,
        ":error"     => $errorMessage,
    ]);
} catch (PDOException $logEx) {}

$statusCode = http_response_code();
if ($statusCode === 401) {
    echo "Unauthorized";
} elseif ($statusCode === 500) {
    echo "Webhook secret not configured";
} else {
    http_response_code(200);
    echo "OK";
}







