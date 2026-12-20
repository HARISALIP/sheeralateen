<?php
/**
 * admin/order_details.php
 * ---------------------------------------------------------
 * View full details of a specific order (Admin View).
 */
require_once __DIR__ . '/../core/bootstrap.php';
Auth::requireRole('super_admin', '../login.php');

$db = Database::getConnection();

// --- POST HANDLER: Update Order Status ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'update_status') {
    if (!csrf_verify($_POST['csrf_token'] ?? null)) {
        flash('error', __('Security token mismatch.'));
        header('Location: order_details.php?id=' . (int)($_POST['order_id'] ?? 0));
        exit;
    }

    $updateOrderId = (int) ($_POST['order_id'] ?? 0);
    $newStatus = $_POST['new_status'] ?? '';
    $newPaymentStatus = $_POST['new_payment_status'] ?? '';
    
    // Automatically set payment to paid if order is marked Delivered
    if ($newStatus === 'Delivered' && (empty($newPaymentStatus) || $newPaymentStatus === 'pending')) {
        $newPaymentStatus = 'paid';
    }
    
    // valid statuses
    $validStatuses = ['New', 'Assigned', 'Accepted', 'Preparing', 'Ready', 'Out For Delivery', 'Delivered', 'Cancelled', 'Returned'];
    $validPaymentStatuses = ['pending', 'paid', 'failed', 'refunded', 'partially_paid', 'partially_refunded', 'unpaid'];
    
    if ($updateOrderId > 0 && in_array($newStatus, $validStatuses) && in_array($newPaymentStatus, $validPaymentStatuses)) {
        $stmt = $db->prepare("SELECT o.order_number, o.shopify_order_id, o.current_status, o.payment_status, o.customer_phone, o.delivery_address, o.total_amount, b.leajlak_shop_id, o.customer_name, o.customer_email, o.leajlak_order_id, o.leajlak_status FROM orders o LEFT JOIN branches b ON o.assigned_branch_id = b.id WHERE o.id = :id");
        $stmt->execute([':id' => $updateOrderId]);
        $orderCheck = $stmt->fetch();
        
        $shouldUpdate = $orderCheck && ($orderCheck['current_status'] !== $newStatus || $orderCheck['payment_status'] !== $newPaymentStatus || ($newStatus === 'Ready' && in_array(strtolower($orderCheck['leajlak_status'] ?? ''), ['canceled', 'cancelled'])));

        if ($shouldUpdate) {
            $update = $db->prepare("UPDATE orders SET current_status = :status, payment_status = :pstatus, updated_at = NOW() WHERE id = :id");
            $update->execute([':status' => $newStatus, ':pstatus' => $newPaymentStatus, ':id' => $updateOrderId]);
            
            if ($orderCheck['current_status'] !== $newStatus) {
                $hist = $db->prepare("INSERT INTO order_status_history (order_id, old_status, new_status, changed_by) VALUES (:oid, :old, :new, :uid)");
                $hist->execute([
                    ':oid' => $updateOrderId,
                    ':old' => $orderCheck['current_status'],
                    ':new' => $newStatus,
                    ':uid' => (int) $_SESSION['user_id']
                ]);
            }
            
            // 2.5 Trigger Leajlak Delivery if moved to 'Ready' or if resending when cancelled
            $leajlakSuccess = true;
            $leajlakError = '';
            $leajlakCancelWarning = '';

            if ($newStatus === 'Ready' && ($orderCheck['current_status'] !== 'Ready' || in_array(strtolower($orderCheck['leajlak_status'] ?? ''), ['canceled', 'cancelled']))) {
                $leajlak = new LeajlakService($db);
                $leajlakResult = $leajlak->createOrderFromRow($orderCheck);
                if (!$leajlakResult['success']) {
                    $leajlakSuccess = false;
                    $leajlakError = $leajlakResult['error'];
                    ActivityLogger::log($_SESSION['user_id'] ?? null, 'leajlak_order_failed', 'Failed to create Leajlak order: ' . $leajlakResult['error'], null, (int) $updateOrderId);
                } else {
                    $dspId = $leajlakResult['leajlak_order_id'] ?? null;
                    if ($dspId) {
                        $db->prepare("UPDATE orders SET leajlak_order_id = :lid, leajlak_status = 'New Order', leajlak_captain_name = NULL, leajlak_captain_phone = NULL WHERE id = :id")->execute([':lid' => $dspId, ':id' => $updateOrderId]);
                    }
                    ActivityLogger::log($_SESSION['user_id'] ?? null, 'leajlak_order_created', 'Leajlak order created: ' . ($dspId ?: ''), null, (int) $updateOrderId);
                }
            } elseif ($orderCheck['current_status'] !== 'Cancelled' && $newStatus === 'Cancelled') {
                // Find dsp_order_id for this order
                $dspId = $orderCheck['leajlak_order_id'] ?? null;
                if (empty($dspId)) {
                    $stmtDsp = $db->prepare("SELECT leajlak_order_id FROM orders WHERE id = :id");
                    $stmtDsp->execute([':id' => $updateOrderId]);
                    $dspId = $stmtDsp->fetchColumn();
                }
                if (empty($dspId)) {
                    $cleanNum = str_replace('#', '', $orderCheck['order_number']);
                    $stmtWh = $db->prepare("SELECT payload FROM webhook_logs WHERE topic = 'leajlak/order_status' AND (payload LIKE :p1 OR payload LIKE :p2) ORDER BY id DESC LIMIT 1");
                    $stmtWh->execute([':p1' => '%"id":"' . $cleanNum . '"%', ':p2' => '%"id":"#' . $cleanNum . '"%']);
                    $whPayload = $stmtWh->fetchColumn();
                    if ($whPayload) {
                        $pDecoded = json_decode($whPayload, true);
                        if (!empty($pDecoded['dsp_order_id'])) {
                            $dspId = (string)$pDecoded['dsp_order_id'];
                            $db->prepare("UPDATE orders SET leajlak_order_id = :lid WHERE id = :id")->execute([':lid' => $dspId, ':id' => $updateOrderId]);
                        }
                    }
                }

                // Only call Leajlak cancel if the order was actually dispatched to Leajlak
                if (!empty($dspId) || in_array($orderCheck['current_status'], ['Ready', 'Out For Delivery']) || (!empty($orderCheck['leajlak_status']) && !in_array(strtolower($orderCheck['leajlak_status']), ['canceled', 'cancelled']))) {
                    $cancelTargetId = !empty($dspId) ? $dspId : str_replace('#', '', $orderCheck['order_number']);
                    $leajlak = new LeajlakService($db);
                    $cancelResult = $leajlak->cancelOrder($cancelTargetId, 'Cancelled in CRM');

                    $errLower = strtolower($cancelResult['error'] ?? '');
                    $isBenignNoOrder = str_contains($errLower, 'no order with this awb') || str_contains($errLower, 'not found') || str_contains($errLower, 'already');

                    if (!$cancelResult['success'] && !$isBenignNoOrder) {
                        $leajlakCancelWarning = $cancelResult['error'];
                        ActivityLogger::log($_SESSION['user_id'] ?? null, 'leajlak_cancel_failed', 'Failed to cancel Leajlak order: ' . $cancelResult['error'], null, (int) $updateOrderId);
                    } else {
                        ActivityLogger::log($_SESSION['user_id'] ?? null, 'leajlak_order_cancelled', 'Cancelled Leajlak order: ' . $cancelTargetId, null, (int) $updateOrderId);
                        $db->prepare("UPDATE orders SET leajlak_status = 'Canceled' WHERE id = :id")->execute([':id' => $updateOrderId]);
                    }
                } else {
                    // Order was in New/Assigned/Preparing and was never dispatched to Leajlak
                    $db->prepare("UPDATE orders SET leajlak_status = 'Canceled' WHERE id = :id")->execute([':id' => $updateOrderId]);
                    ActivityLogger::log($_SESSION['user_id'] ?? null, 'order_cancelled', "Order {$orderCheck['order_number']} cancelled before dispatch to Leajlak", null, (int) $updateOrderId);
                }
            }
            
            if ($orderCheck['shopify_order_id']) {
                $queue = new SyncQueue($db);
                if ($orderCheck['current_status'] !== $newStatus) {
                    $queue->enqueue('order', $updateOrderId, $orderCheck['shopify_order_id'], 'push_status');
                }
                if ($orderCheck['payment_status'] !== $newPaymentStatus) {
                    $queue->enqueue('order', $updateOrderId, $orderCheck['shopify_order_id'], 'push_payment');
                }
            }
            
            if (!empty($leajlakCancelWarning)) {
                flash('warning', __('Order #:num marked Cancelled locally, but Leajlak Cancel reported: :error', [':num' => $orderCheck['order_number'], ':error' => $leajlakCancelWarning]));
            } elseif (!$leajlakSuccess) {
                flash('warning', __('Order #:num updated locally, but Leajlak Dispatch FAILED: :error', [':num' => $orderCheck['order_number'], ':error' => $leajlakError]));
            } else {
                flash('success', __('Order #:num updated and synced to Shopify.', [':num' => $orderCheck['order_number']]));
            }
        }
    }
    header('Location: order_details.php?id=' . $updateOrderId);
    exit;
}

// --- POST HANDLER: Update Payment Status ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'update_payment_status') {
    $updateOrderId = (int)($_POST['order_id'] ?? 0);
    if (!csrf_verify($_POST['csrf_token'] ?? null)) {
        flash('error', __('Security token mismatch.'));
        header('Location: order_details.php?id=' . $updateOrderId);
        exit;
    }

    $newPaymentStatus = strtolower(trim($_POST['new_payment_status'] ?? ''));
    $validPaymentStatuses = ['pending', 'paid', 'failed', 'refunded', 'partially_paid', 'partially_refunded', 'unpaid'];

    if ($updateOrderId > 0 && in_array($newPaymentStatus, $validPaymentStatuses)) {
        $stmt = $db->prepare("SELECT order_number, shopify_order_id, payment_status FROM orders WHERE id = :id AND deleted_at IS NULL");
        $stmt->execute([':id' => $updateOrderId]);
        $orderCheck = $stmt->fetch();

        if ($orderCheck && $orderCheck['payment_status'] !== $newPaymentStatus) {
            $oldPayment = $orderCheck['payment_status'];
            $db->prepare("UPDATE orders SET payment_status = :pstatus, updated_at = NOW() WHERE id = :id")
               ->execute([':pstatus' => $newPaymentStatus, ':id' => $updateOrderId]);

            ActivityLogger::log($_SESSION['user_id'] ?? null, 'payment_status_update', "Order {$orderCheck['order_number']} payment changed: {$oldPayment} -> {$newPaymentStatus}", null, $updateOrderId);

            if ($orderCheck['shopify_order_id']) {
                $queue = new SyncQueue($db);
                $queue->enqueue('order', $updateOrderId, $orderCheck['shopify_order_id'], 'push_payment');
                try {
                    $api = new ShopifyService($db);
                    $sync = new ShopifySyncService($db, $api, $queue);
                    $sync->processQueue(5);
                } catch (Exception $e) {}
            }

            flash('success', __('Order #:num payment status updated to :status.', [':num' => $orderCheck['order_number'], ':status' => is_rtl() ? translate_status($newPaymentStatus) : ucfirst(str_replace('_', ' ', $newPaymentStatus))]));
        }
    }
    header('Location: order_details.php?id=' . $updateOrderId);
    exit;
}

// Auto-calibrate: ensure any Delivered order with non-paid payment status is set to paid
try {
    $db->exec("UPDATE orders SET payment_status = 'paid', updated_at = NOW() WHERE current_status = 'Delivered' AND payment_status != 'paid' AND deleted_at IS NULL");
} catch (\Throwable $e) {}

// Handle branch reassignment
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'update_branch') {
    if (!csrf_verify($_POST['csrf_token'] ?? '')) {
        flash('error', __('Security check failed. Please try again.'));
        header('Location: order_details.php?id=' . (int)($_POST['order_id'] ?? 0));
        exit;
    }
    $updateOrderId = (int)($_POST['order_id'] ?? 0);
    $newBranchId   = (int)($_POST['new_branch_id'] ?? 0);
    $dispatchNow   = !empty($_POST['dispatch_immediately']);

    if ($updateOrderId > 0 && $newBranchId > 0) {
        $bCheck = $db->prepare("SELECT branch_name, leajlak_shop_id FROM branches WHERE id = :id AND deleted_at IS NULL");
        $bCheck->execute([':id' => $newBranchId]);
        $branchInfo = $bCheck->fetch();
        if ($branchInfo) {
            $bName = $branchInfo['branch_name'];
            $stmtU = $db->prepare("UPDATE orders SET assigned_branch_id = :bid, updated_at = NOW() WHERE id = :id");
            $stmtU->execute([':bid' => $newBranchId, ':id' => $updateOrderId]);
            ActivityLogger::log($_SESSION['user_id'] ?? null, 'order_branch_reassigned', "Branch reassigned to " . $bName, null, $updateOrderId);
            flash('success', __('Branch reassigned to :branch successfully.', [':branch' => $bName]));

            if ($dispatchNow) {
                // Fetch full updated order row
                $stmtFull = $db->prepare("SELECT o.*, b.leajlak_shop_id, b.branch_name FROM orders o LEFT JOIN branches b ON o.assigned_branch_id = b.id WHERE o.id = :id");
                $stmtFull->execute([':id' => $updateOrderId]);
                $freshOrder = $stmtFull->fetch();

                if ($freshOrder) {
                    $leajlak = new LeajlakService($db);
                    $leajlakResult = $leajlak->createOrderFromRow($freshOrder);
                    if (!$leajlakResult['success']) {
                        $err = $leajlakResult['error'];
                        ActivityLogger::log($_SESSION['user_id'] ?? null, 'leajlak_order_failed', 'Failed to create Leajlak order: ' . $err, null, $updateOrderId);
                        flash('warning', __('Branch updated to :branch, but Leajlak Dispatch FAILED: :error', [':branch' => $bName, ':error' => $err]));
                    } else {
                        $dspId = $leajlakResult['leajlak_order_id'] ?? null;
                        $db->prepare("UPDATE orders SET current_status = 'Ready', leajlak_order_id = :lid, leajlak_status = 'New Order', leajlak_captain_name = NULL, leajlak_captain_phone = NULL, updated_at = NOW() WHERE id = :id")->execute([':lid' => $dspId, ':id' => $updateOrderId]);
                        ActivityLogger::log($_SESSION['user_id'] ?? null, 'leajlak_order_created', 'Leajlak order created: ' . ($dspId ?: ''), null, $updateOrderId);
                        flash('success', __('Branch reassigned to :branch AND dispatched to Leajlak successfully!', [':branch' => $bName]));
                    }
                }
            }
        }
    }
    header('Location: order_details.php?id=' . $updateOrderId);
    exit;
}

// Handle manual dispatch to Leajlak
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'dispatch_leajlak') {
    if (!csrf_verify($_POST['csrf_token'] ?? '')) {
        flash('error', __('Security check failed. Please try again.'));
        header('Location: order_details.php?id=' . (int)($_POST['order_id'] ?? 0));
        exit;
    }
    $updateOrderId = (int)($_POST['order_id'] ?? 0);
    if ($updateOrderId > 0) {
        $stmt = $db->prepare("SELECT o.*, b.branch_name, b.leajlak_shop_id FROM orders o LEFT JOIN branches b ON o.assigned_branch_id = b.id WHERE o.id = :id");
        $stmt->execute([':id' => $updateOrderId]);
        $orderCheck = $stmt->fetch();
        
        if ($orderCheck) {
            $leajlak = new LeajlakService($db);
            $leajlakResult = $leajlak->createOrderFromRow($orderCheck);
            if (!$leajlakResult['success']) {
                $err = $leajlakResult['error'];
                ActivityLogger::log($_SESSION['user_id'] ?? null, 'leajlak_order_failed', 'Failed to create Leajlak order: ' . $err, null, $updateOrderId);
                flash('error', __('Leajlak Dispatch FAILED: :error', [':error' => $err]));
            } else {
                $dspId = $leajlakResult['leajlak_order_id'] ?? null;
                $db->prepare("UPDATE orders SET current_status = 'Ready', leajlak_order_id = :lid, leajlak_status = 'New Order', leajlak_captain_name = NULL, leajlak_captain_phone = NULL, updated_at = NOW() WHERE id = :id")->execute([':lid' => $dspId, ':id' => $updateOrderId]);
                ActivityLogger::log($_SESSION['user_id'] ?? null, 'leajlak_order_created', 'Leajlak order created: ' . ($dspId ?: ''), null, $updateOrderId);
                flash('success', __('Order successfully dispatched to Leajlak for :branch!', [':branch' => $orderCheck['branch_name']]));
            }
        }
    }
    header('Location: order_details.php?id=' . $updateOrderId);
    exit;
}

$orderId = (int) ($_GET['id'] ?? 0);

if (!$orderId) {
    flash('error', __('Invalid order ID.'));
    header('Location: orders.php');
    exit;
}

// Fetch order details and the assigned branch name
$stmt = $db->prepare("
    SELECT o.*, b.branch_name 
    FROM orders o 
    LEFT JOIN branches b ON o.assigned_branch_id = b.id 
    WHERE o.id = :id AND o.deleted_at IS NULL
");
$stmt->execute([':id' => $orderId]);
$order = $stmt->fetch();

if (isset($_GET['ajax_status'])) {
    header('Content-Type: application/json');
    if (!$order) {
        echo json_encode(['error' => 'not found']);
        exit;
    }
    echo json_encode([
        'id'             => (int) $order['id'],
        'current_status' => (string) $order['current_status'],
        'payment_status' => (string) ($order['payment_status'] ?? ''),
        'leajlak_status' => (string) ($order['leajlak_status'] ?? ''),
        'updated_at'     => (string) $order['updated_at'],
        'is_final'       => false
    ]);
    exit;
}

// Check if recent Leajlak dispatch failed for this order
$leajlakFailedLog = null;
if ($order) {
    $lastLogStmt = $db->prepare("SELECT description, created_at FROM activity_logs WHERE order_id = :oid AND action = 'leajlak_order_failed' ORDER BY id DESC LIMIT 1");
    $lastLogStmt->execute([':oid' => $order['id']]);
    $leajlakFailedLog = $lastLogStmt->fetch();
}

// Known inactive Leajlak shops
$leajlakInactiveShopIds = [17088, 17089, 17090, 17091, 17092, 17093, 17094, 17095, 17096, 17099, 17100];

// Calculate next Leajlak Client ID attempt (e.g. 1147 or 1147(1))
$baseNum = preg_replace('/[^0-9A-Za-z]/', '', $order['order_number'] ?? '');
$prevLogsStmt = $db->prepare("SELECT COUNT(*) FROM activity_logs WHERE order_id = :oid AND action = 'leajlak_order_created'");
$prevLogsStmt->execute([':oid' => $order['id']]);
$prevCreatedCount = (int)$prevLogsStmt->fetchColumn();
$nextAttemptNum = $prevCreatedCount > 0 ? $prevCreatedCount : (!empty($order['leajlak_order_id']) || in_array(strtolower($order['leajlak_status'] ?? ''), ['canceled', 'cancelled']) ? 1 : 0);
$nextDispatchId = $nextAttemptNum > 0 ? "{$baseNum}({$nextAttemptNum})" : $baseNum;

// Fetch all active branches for branch reassignment
$allBranches = $db->query("SELECT id, branch_name, leajlak_shop_id FROM branches WHERE deleted_at IS NULL ORDER BY branch_name ASC")->fetchAll();

if (!$order) {
    flash('error', __('Order not found.'));
    header('Location: orders.php');
    exit;
}

// Fetch order items
$itemStmt = $db->prepare("SELECT * FROM order_items WHERE order_id = :id ORDER BY id ASC");
$itemStmt->execute([':id' => $orderId]);
$items = $itemStmt->fetchAll();

// Check Branch Stock Availability (Option B)
$inventoryService = new InventoryService($db);
$stockStatus = $inventoryService->checkOrderStockStatus($orderId, (int)($order['assigned_branch_id'] ?? 0));

$pageTitle = __('Order Details') . ' #' . $order['order_number'];
require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/includes/sidebar.php';
require_once __DIR__ . '/includes/topbar.php';

function statusBadge($s) {
    $class = match($s) {
        'New' => 'pending',
        'Assigned', 'Accepted' => 'processing',
        'Preparing', 'Ready', 'Out For Delivery' => 'info',
        'Delivered' => 'completed',
        'Cancelled', 'Returned' => 'inactive',
        default => 'pending'
    };
    return "<span class=\"status $class\">" . e(translate_status($s)) . "</span>";
}
?>

<div class="page-header" style="display: flex; justify-content: space-between; align-items: center;">
    <div>
        <h1 class="page-title"><?= e(__('Order')) ?> <?= e($order['order_number']) ?></h1>
        <p class="page-subtitle"><?= date('F j, Y, g:i a', strtotime($order['created_at'])) ?></p>
    </div>
    <div>
        <a href="orders.php" class="btn btn-outline"><i class="fa-solid <?= is_rtl() ? 'fa-arrow-right' : 'fa-arrow-left' ?>"></i> <?= e(__('Back to Orders')) ?></a>
    </div>
</div>

<?php if (!$stockStatus['all_in_stock']): ?>
<div style="background:#fffbeb; border:1px solid #fef3c7; border-inline-start:4px solid #f59e0b; border-radius:8px; padding:14px 18px; margin-bottom:24px; color:#92400e; display:flex; align-items:flex-start; gap:14px;">
    <i class="fa-solid fa-triangle-exclamation" style="font-size:1.4rem; color:#f59e0b; margin-top:2px;"></i>
    <div>
        <strong style="font-size:1rem; display:block; margin-bottom:4px;"><?= e(__('Stock Warning: Items Out of Stock at Assigned Branch (:branch)', [':branch' => $order['branch_name'] ?? __('Branch')])) ?></strong>
        <p style="margin:0 0 6px 0; font-size:0.9rem;"><?= e(__('The following item(s) in this order have insufficient stock at this branch:')) ?></p>
        <ul style="margin:0; margin-bottom:8px; margin-inline-start:18px; padding:0; font-size:0.88rem;">
            <?php foreach ($stockStatus['out_of_stock_items'] as $oos): ?>
                <li><strong><?= e($oos['item_name']) ?></strong> (<?= e(__('Ordered:')) ?> <?= $oos['required'] ?>, <?= e(__('Available at branch:')) ?> <?= $oos['available'] ?>)</li>
            <?php endforeach; ?>
        </ul>
        <?php if (!empty($stockStatus['suggested_branch'])): ?>
            <div style="background:#fef3c7; padding:6px 10px; border-radius:6px; font-size:0.85rem; display:inline-block;">
                <i class="fa-solid fa-store"></i> <?= e(__('Suggested Alternative:')) ?> <strong><?= e($stockStatus['suggested_branch']['branch_name']) ?></strong> <?= e(__('has stock')) ?> (<?= $stockStatus['suggested_branch']['available_quantity'] ?> <?= e(__('available')) ?>). <?= e(__('Phone:')) ?> <?= e($stockStatus['suggested_branch']['phone'] ?? __('N/A')) ?>
            </div>
        <?php endif; ?>
    </div>
</div>
<?php endif; ?>

<div class="dashboard-grid" style="grid-template-columns: repeat(auto-fit, minmax(300px, 1fr));">
    
    <!-- Customer Details Card -->
    <div class="card">
        <div class="card-header">
            <h2 class="card-title"><i class="fa-regular fa-user" style="margin-inline-end: 8px;"></i> <?= e(__('Customer Details')) ?></h2>
        </div>
        <div class="card-body">
            <p style="margin-bottom: 8px;"><strong><?= e(__('Name:')) ?></strong> <?= e($order['customer_name'] ?: __('N/A')) ?></p>
            <p style="margin-bottom: 8px;">
                <strong><?= e(__('Email:')) ?></strong> 
                <?php if ($order['customer_email']): ?>
                    <a href="mailto:<?= e($order['customer_email']) ?>"><?= e($order['customer_email']) ?></a>
                <?php else: ?>
                    <span class="text-muted"><?= e(__('Not provided')) ?></span>
                <?php endif; ?>
            </p>
            <p style="margin-bottom: 8px;">
                <strong><?= e(__('Phone:')) ?></strong> 
                <?php if ($order['customer_phone']): ?>
                    <a href="tel:<?= e($order['customer_phone']) ?>"><?= e($order['customer_phone']) ?></a>
                <?php else: ?>
                    <span class="text-muted"><?= e(__('Not provided')) ?></span>
                <?php endif; ?>
            </p>
            <div style="margin-top: 16px; padding-top: 16px; border-top: 1px solid var(--border-color);">
                <strong style="display: block; margin-bottom: 8px;"><?= e(__('Delivery Address:')) ?></strong>
                <div style="line-height: 1.6; color: var(--text-color);">
                    <?php
                        $addrStr = $order['delivery_address'];
                        $addrObj = json_decode($addrStr, true);
                        if (is_array($addrObj)) {
                            if (!empty($addrObj['address1'])) echo "<strong>" . e(__('Address:')) . "</strong> " . e($addrObj['address1']) . "<br>";
                            if (!empty($addrObj['address2'])) echo "<strong>" . e(__('Apartment/Suite:')) . "</strong> " . e($addrObj['address2']) . "<br>";
                            if (!empty($addrObj['city'])) echo "<strong>" . e(__('City:')) . "</strong> " . e($addrObj['city']) . "<br>";
                            if (!empty($addrObj['province'])) echo "<strong>" . e(__('Province:')) . "</strong> " . e($addrObj['province']) . "<br>";
                            if (!empty($addrObj['zip'])) echo "<strong>" . e(__('Postal Code:')) . "</strong> " . e($addrObj['zip']) . "<br>";
                            if (!empty($addrObj['country'])) echo "<strong>" . e(__('Country:')) . "</strong> " . e($addrObj['country']) . "<br>";
                        } else {
                            echo nl2br(e($addrStr ?: __('No address provided.')));
                        }
                    ?>
                </div>
            </div>
        </div>
    </div>

    <!-- Order Summary Card -->
    <div class="card">
        <div class="card-header">
            <h2 class="card-title"><i class="fa-solid fa-receipt" style="margin-inline-end: 8px;"></i> <?= e(__('Order Summary')) ?></h2>
        </div>
        <div class="card-body">
            
            <div style="display: flex; justify-content: space-between; margin-bottom: 12px; align-items: center;">
                <strong><?= e(__('Assigned Branch:')) ?></strong>
                <div style="display: flex; align-items: center; gap: 8px;">
                    <span id="assigned-branch-name"><?= $order['branch_name'] ? e($order['branch_name']) : '<span class="text-muted">' . e(__('Unassigned')) . '</span>' ?></span>
                    <button type="button"
                            onclick="document.getElementById('modal-change-branch').style.display='flex'"
                            title="<?= e(__('Reassign Branch')) ?>"
                            style="background: none; border: 1px solid #cbd5e1; border-radius: 5px; padding: 2px 7px; cursor: pointer; color: #64748b; font-size: 0.78rem; display: inline-flex; align-items: center; gap: 4px; line-height: 1.4;">
                        <i class="fa-solid fa-pen-to-square" style="font-size: 0.72rem;"></i> <?= e(__('Reassign')) ?>
                    </button>
                </div>
            </div>

            <div style="display: flex; justify-content: space-between; margin-bottom: 12px; align-items: center;">
                <strong><?= e(__('Order Status:')) ?></strong>
                <?= statusBadge($order['current_status']) ?>
            </div>
            
            <div style="display: flex; justify-content: space-between; margin-bottom: 12px; align-items: center;">
                <strong><?= e(__('Payment Status:')) ?></strong>
                <div style="display: flex; align-items: center; gap: 8px;">
                    <?php
                        $pClass = $order['payment_status'] === 'paid' ? 'success' : ($order['payment_status'] === 'failed' ? 'danger' : 'warning');
                    ?>
                    <span class="status <?= $pClass ?>"><?= e(is_rtl() ? translate_status($order['payment_status']) : ucfirst(str_replace('_', ' ', $order['payment_status']))) ?></span>
                    <button type="button"
                            onclick="document.getElementById('modal-update-payment').classList.add('show')"
                            title="<?= e(__('Change Payment Status')) ?>"
                            style="background: none; border: 1px solid #cbd5e1; border-radius: 5px; padding: 2px 7px; cursor: pointer; color: #64748b; font-size: 0.78rem; display: inline-flex; align-items: center; gap: 4px; line-height: 1.4;">
                        <i class="fa-solid fa-pen-to-square" style="font-size: 0.72rem;"></i> <?= e(__('Change')) ?>
                    </button>
                </div>
            </div>
            
                        <div style="display: flex; justify-content: space-between; margin-bottom: 12px; align-items: center;">
                <strong><?= e(__('Captain Name:')) ?></strong>
                <span style="font-weight: 500; color: var(--text-color);">
                    <?= !empty($order['leajlak_captain_name']) ? e($order['leajlak_captain_name']) : '<span class="text-muted">' . e(__('Not assigned')) . '</span>' ?>
                </span>
            </div>

            <?php if ($order['shopify_order_number']): ?>
            <div style="display: flex; justify-content: space-between; margin-bottom: 12px;">
                <strong><?= e(__('Shopify Order #:')) ?></strong>
                <span><?= e($order['shopify_order_number']) ?></span>
            </div>
            <?php endif; ?>

            <?php 
                $itemsSubtotal = 0;
                foreach ($items as $it) {
                    $itemsSubtotal += (float)$it['subtotal'];
                }
                $shippingFee = isset($order['shipping_fee']) && (float)$order['shipping_fee'] > 0 
                    ? (float)$order['shipping_fee'] 
                    : max(0, round((float)$order['total_amount'] - $itemsSubtotal, 2));
            ?>

            <div style="margin-top: 14px; padding-top: 14px; border-top: 1px solid var(--border-color);">
                <div style="display: flex; justify-content: space-between; margin-bottom: 8px; color: var(--text-color); font-size: 0.92rem;">
                    <span><?= e(__('Items Subtotal:')) ?></span>
                    <span><?= get_setting($db, 'currency_symbol', 'SAR') . ' ' . number_format($itemsSubtotal, 2) ?></span>
                </div>
                <div style="display: flex; justify-content: space-between; margin-bottom: 8px; color: var(--text-color); font-size: 0.92rem;">
                    <span><i class="fa-solid fa-truck" style="margin-inline-end: 6px; color: #64748b;"></i><?= e(__('Shipping Fee:')) ?></span>
                    <span>
                        <?php if ($shippingFee > 0): ?>
                            <strong><?= get_setting($db, 'currency_symbol', 'SAR') . ' ' . number_format($shippingFee, 2) ?></strong>
                        <?php else: ?>
                            <span style="color: #10b981; font-weight: 600;"><?= e(__('Free')) ?></span>
                        <?php endif; ?>
                    </span>
                </div>
            </div>
            
            <div style="margin-top: 10px; padding-top: 12px; border-top: 1px dashed var(--border-color); display: flex; justify-content: space-between; font-size: 1.25rem;">
                <strong><?= e(__('Total Amount:')) ?></strong>
                <strong style="color: #0f172a;"><?= get_setting($db, 'currency_symbol', 'SAR') . ' ' . number_format($order['total_amount'], 2) ?></strong>
            </div>
            
            <?php if ($leajlakFailedLog): ?>
            <div style="margin-top: 16px; background: #fef2f2; border: 1px solid #fecaca; border-inline-start: 4px solid #ef4444; border-radius: 6px; padding: 12px; font-size: 0.84rem; color: #991b1b;">
                <strong><i class="fa-solid fa-triangle-exclamation"></i> <?= e(__('Leajlak Error:')) ?></strong>
                <div style="margin-top: 4px;"><?= e($leajlakFailedLog['description']) ?></div>
            </div>
            <?php endif; ?>

            <div style="margin-top: 16px; padding-top: 16px; display: flex; justify-content: flex-end;">
                <button class="btn btn-outline btn-update-status" 
                        data-id="<?= $order['id'] ?>"
                        data-number="<?= e($order['order_number']) ?>"
                        data-status="<?= e($order['current_status']) ?>"
                        data-payment="<?= e($order['payment_status']) ?>">
                    <?= e(__('Update Status')) ?>
                </button>
            </div>
        </div>
    </div>

</div>

<!-- Leajlak Tracking Progress UI -->
<style>
.tracking-container {
    padding: 30px 15px;
    background: #fff;
    border-radius: 8px;
}
.tracking-header {
    margin-bottom: 30px;
}
.tracking-header h3 {
    margin: 0;
    color: #637286;
    font-size: 1.5rem;
    font-weight: 500;
}
.tracking-header p {
    margin: 5px 0 0;
    color: #8c98a4;
    font-size: 0.9rem;
}
.progress-track {
    display: flex;
    justify-content: space-between;
    align-items: flex-start;
    position: relative;
    padding-top: 20px;
    margin-bottom: 20px;
}
.progress-track::before {
    content: '';
    position: absolute;
    top: 40px;
    left: 40px;
    right: 40px;
    height: 2px;
    background: #e2e8f0;
    z-index: 0;
}
.step {
    position: relative;
    z-index: 1;
    text-align: center;
    width: 20%;
}
.step-icon {
    width: 44px;
    height: 44px;
    border-radius: 50%;
    background: #fff;
    border: 2px solid #e2e8f0;
    display: flex;
    align-items: center;
    justify-content: center;
    margin: 0 auto 15px;
    color: #a0aec0;
    font-size: 1.1rem;
    transition: all 0.3s;
}
.step.active .step-icon, .step.completed .step-icon {
    background: #10b981;
    border-color: #10b981;
    color: #fff;
}
.step.current .step-icon {
    background: #3b82f6;
    border-color: #3b82f6;
    color: #fff;
}
.step.cancelled .step-icon {
    background: #ef4444 !important;
    border-color: #ef4444 !important;
    color: #fff !important;
    box-shadow: 0 0 0 4px rgba(239, 68, 68, 0.2);
}
.step h4 {
    margin: 0 0 5px;
    font-size: 0.9rem;
    color: #4a5568;
    font-weight: 600;
}
.step p {
    margin: 0;
    font-size: 0.8rem;
    color: #a0aec0;
}
.step.active h4, .step.current h4 {
    color: #1a202c;
}
.step.current h4 {
    color: #3b82f6;
}
.step.cancelled h4 {
    color: #ef4444 !important;
    font-weight: 700;
}
.step.cancelled p {
    color: #ef4444 !important;
    font-weight: 500;
}
.step.faded {
    opacity: 0.45;
}
.tracking-header-row {
    display: flex;
    justify-content: space-between;
    align-items: center;
    flex-wrap: wrap;
    gap: 12px;
    margin-bottom: 25px;
}
.tracking-title-wrap {
    display: flex;
    align-items: center;
    gap: 12px;
}
.tracking-badge-cancelled {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    background: #fee2e2;
    color: #dc2626;
    border: 1px solid #fca5a5;
    font-size: 0.78rem;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.5px;
    padding: 3px 12px;
    border-radius: 9999px;
}
.cancelled-alert-banner {
    display: flex;
    align-items: center;
    gap: 12px;
    background: #fef2f2;
    border: 1px solid #fee2e2;
    border-inline-start: 4px solid #ef4444;
    border-radius: 8px;
    padding: 12px 16px;
    margin-bottom: 24px;
    color: #991b1b;
}
.cancelled-alert-banner i {
    font-size: 1.35rem;
    color: #ef4444;
}
.cancelled-alert-banner strong {
    display: block;
    font-size: 0.95rem;
    color: #991b1b;
    margin-bottom: 2px;
}
.cancelled-alert-banner p {
    margin: 0;
    font-size: 0.85rem;
    color: #b91c1c;
}
.captain-card {
    background: #f8fafc;
    border: 1px dashed #cbd5e1;
    border-radius: 8px;
    padding: 15px;
    margin-top: 20px;
    display: flex;
    align-items: center;
    gap: 15px;
}
.captain-avatar {
    width: 50px;
    height: 50px;
    background: #e2e8f0;
    border-radius: 50%;
    display: flex;
    align-items: center;
    justify-content: center;
    color: #64748b;
    font-size: 1.5rem;
}
.captain-info h4 { margin: 0 0 4px; font-size: 1rem; color: #1e293b; }
.captain-info p { margin: 0; font-size: 0.85rem; color: #64748b; }
@media (max-width: 768px) {
    .step p {
        display: none !important;
    }
    .step h4 {
        font-size: 0.75rem;
        margin-top: 6px;
        line-height: 1.2;
    }
    .step-icon {
        width: 38px;
        height: 38px;
        font-size: 0.95rem;
    }
}
</style>

<div class="card" style="margin-top: 24px;">
    <div class="card-body tracking-container">
        <?php
            $isCancelled = ($order['current_status'] === 'Cancelled');
            $isReturned  = ($order['current_status'] === 'Returned');

            $statusMap = [
                'order accept' => 2, 'start ride' => 2, 'reached shop' => 2,
                'order picked' => 3,
                'shipped' => 4, 'reached destination' => 4, 're route' => 4,
                'delivered' => 5
            ];

            if ($isCancelled) {
                // Determine stage reached before cancellation from order status history
                $stmtPrev = $db->prepare("
                    SELECT notes FROM order_status_history 
                    WHERE order_id = :oid 
                      AND notes LIKE 'Leajlak webhook:%' 
                      AND notes NOT LIKE '%Cancel%' 
                    ORDER BY id DESC LIMIT 1
                ");
                $stmtPrev->execute([':oid' => $order['id']]);
                $lastNote = strtolower($stmtPrev->fetchColumn() ?: '');

                if (strpos($lastNote, 'ship') !== false || strpos($lastNote, 'destination') !== false || strpos($lastNote, 'route') !== false) {
                    $cancelledStep = 4;
                } elseif (strpos($lastNote, 'pick') !== false) {
                    $cancelledStep = 3;
                } elseif (strpos($lastNote, 'shop') !== false || strpos($lastNote, 'accept') !== false || strpos($lastNote, 'ride') !== false || !empty($order['leajlak_captain_name'])) {
                    $cancelledStep = 2;
                } else {
                    $cancelledStep = 1;
                }
                $currentStep = $cancelledStep;
            } else {
                $cancelledStep = 0;
                if (!empty($order['leajlak_status'])) {
                    $currentStep = $statusMap[strtolower($order['leajlak_status'])] ?? 1;
                } else {
                    $fallback = ['New'=>0, 'Assigned'=>0, 'Accepted'=>0, 'Preparing'=>0, 'Ready'=>1, 'Out For Delivery'=>4, 'Delivered'=>5];
                    $currentStep = $fallback[$order['current_status']] ?? 1;
                }
            }

            $lStatusLower = strtolower($order['leajlak_status'] ?? '');
            $step2Desc = __('Your order has been accepted');
            if ($lStatusLower === 'reached shop') {
                $step2Desc = __('Driver arrived at branch');
            } elseif ($lStatusLower === 'start ride') {
                $step2Desc = __('Driver on the way to branch');
            } elseif ($lStatusLower === 'order accept') {
                $step2Desc = __('Driver assigned & accepted');
            }
        ?>

        <div class="tracking-header-row">
            <div>
                <div class="tracking-title-wrap">
                    <h3 style="margin: 0; color: #637286; font-size: 1.5rem; font-weight: 500;"><?= e(__('Order Tracking')) ?></h3>
                    <?php if ($isCancelled): ?>
                        <span class="tracking-badge-cancelled"><i class="fa-solid fa-ban"></i> <?= e(translate_status('Cancelled')) ?></span>
                    <?php elseif ($isReturned): ?>
                        <span class="tracking-badge-cancelled" style="background: #fef3c7; color: #b45309; border-color: #fcd34d;"><i class="fa-solid fa-arrow-rotate-left"></i> <?= e(translate_status('Returned')) ?></span>
                    <?php endif; ?>
                </div>
                <p style="margin: 5px 0 0; color: #8c98a4; font-size: 0.9rem;"><?= e(__('Follow your order journey in real-time')) ?></p>
            </div>
        </div>

        <?php if ($isCancelled): ?>
        <div class="cancelled-alert-banner">
            <i class="fa-solid fa-circle-xmark"></i>
            <div>
                <strong><?= e(__('Order Cancelled')) ?></strong>
                <p><?= e(__('This order was cancelled on Leajlak. Delivery has been terminated.')) ?></p>
            </div>
        </div>
        <?php endif; ?>

        <div class="progress-track">
            <?php
                $getStepState = function($stepNum) use ($isCancelled, $cancelledStep, $currentStep) {
                    if ($isCancelled) {
                        if ($stepNum < $cancelledStep) {
                            return ['class' => 'completed', 'icon' => 'fa-check'];
                        } elseif ($stepNum == $cancelledStep) {
                            return ['class' => 'cancelled', 'icon' => 'fa-xmark'];
                        } else {
                            return ['class' => 'faded', 'icon' => null];
                        }
                    } else {
                        if ($currentStep >= $stepNum) {
                            return ['class' => ($currentStep == $stepNum ? 'current' : 'completed'), 'icon' => null];
                        }
                        return ['class' => '', 'icon' => null];
                    }
                };

                $s1 = $getStepState(1);
                $s2 = $getStepState(2);
                $s3 = $getStepState(3);
                $s4 = $getStepState(4);
                $s5 = $getStepState(5);
            ?>

            <div class="step <?= $s1['class'] ?>">
                <div class="step-icon"><i class="fa-solid <?= $s1['icon'] ?: 'fa-check' ?>"></i></div>
                <h4><?= e(__('New Order')) ?></h4>
                <p><?= ($isCancelled && $cancelledStep == 1) ? e(__('Cancelled at this stage')) : e(__('New order is placed')) ?></p>
            </div>
            <div class="step <?= $s2['class'] ?>">
                <div class="step-icon"><i class="fa-solid <?= $s2['icon'] ?: 'fa-check' ?>"></i></div>
                <h4><?= e(__('Order Accept')) ?></h4>
                <p><?= ($isCancelled && $cancelledStep == 2) ? e(__('Cancelled at this stage')) : e($step2Desc) ?></p>
            </div>
            <div class="step <?= $s3['class'] ?>">
                <div class="step-icon"><i class="fa-solid <?= $s3['icon'] ?: 'fa-motorcycle' ?>"></i></div>
                <h4><?= e(__('Order Picked')) ?></h4>
                <p><?= ($isCancelled && $cancelledStep == 3) ? e(__('Cancelled at this stage')) : e(__('Order picked up from shop')) ?></p>
            </div>
            <div class="step <?= $s4['class'] ?>">
                <div class="step-icon"><i class="fa-solid <?= $s4['icon'] ?: 'fa-truck-fast' ?>"></i></div>
                <h4><?= e(__('Shipped')) ?></h4>
                <p><?= ($isCancelled && $cancelledStep == 4) ? e(__('Cancelled at this stage')) : e(__('Order is on the way to you')) ?></p>
            </div>
            <div class="step <?= $s5['class'] ?>">
                <div class="step-icon"><i class="fa-solid <?= $s5['icon'] ?: 'fa-check' ?>"></i></div>
                <h4><?= e(__('Delivered')) ?></h4>
                <p><?= e(__('Order successfully delivered')) ?></p>
            </div>
        </div>

        <?php if (!empty($order['leajlak_captain_name'])): ?>
        <div class="captain-card">
            <div class="captain-avatar"><i class="fa-solid fa-motorcycle"></i></div>
            <div class="captain-info">
                <h4><?= e($order['leajlak_captain_name']) ?></h4>
                <p><?= !empty($order['leajlak_captain_phone']) ? '<i class="fa-solid fa-phone"></i> ' . e($order['leajlak_captain_phone']) : e(__('Delivery Captain')) ?></p>
            </div>
        </div>
        <?php endif; ?>

    </div>
</div>

<!-- Order Items -->
<div class="card" style="margin-top: 24px;">
    <div class="card-header">
        <h2 class="card-title"><i class="fa-solid fa-box-open" style="margin-inline-end: 8px;"></i> <?= e(__('Items Ordered')) ?></h2>
    </div>
    <div class="table-responsive">
        <table class="table">
            <thead>
                <tr>
                    <th><?= e(__('Item')) ?></th>
                    <th><?= e(__('SKU')) ?></th>
                    <th class="text-right"><?= e(__('Price')) ?></th>
                    <th class="text-center"><?= e(__('Qty')) ?></th>
                    <th class="text-right"><?= e(__('Total')) ?></th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($items)): ?>
                    <tr>
                        <td colspan="5" class="empty-state" style="padding: 32px; text-align: center;">
                            <p><?= e(__('No items found for this order.')) ?></p>
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($items as $item): ?>
                    <tr>
                        <td>
                            <strong><?= e($item['item_name']) ?></strong>
                        </td>
                        <td class="text-muted"><?= e($item['sku'] ?: __('N/A')) ?></td>
                        <td class="text-right"><?= get_setting($db, 'currency_symbol', 'SAR') . ' ' . number_format($item['unit_price'], 2) ?></td>
                        <td class="text-center">x<?= (int)$item['quantity'] ?></td>
                        <td class="text-right"><strong><?= get_setting($db, 'currency_symbol', 'SAR') . ' ' . number_format($item['subtotal'], 2) ?></strong></td>
                    </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
            <tfoot>
                <tr style="border-top: 1px solid var(--border-color);">
                    <td colspan="4" class="text-right" style="padding-top: 12px; color: #64748b; font-weight: 500;"><?= e(__('Items Subtotal:')) ?></td>
                    <td class="text-right" style="padding-top: 12px; font-weight: 600;"><?= get_setting($db, 'currency_symbol', 'SAR') . ' ' . number_format($itemsSubtotal, 2) ?></td>
                </tr>
                <tr>
                    <td colspan="4" class="text-right" style="color: #64748b; font-weight: 500;"><i class="fa-solid fa-truck" style="margin-inline-end: 4px;"></i> <?= e(__('Shipping Fee:')) ?></td>
                    <td class="text-right" style="font-weight: 600;">
                        <?php if ($shippingFee > 0): ?>
                            <?= get_setting($db, 'currency_symbol', 'SAR') . ' ' . number_format($shippingFee, 2) ?>
                        <?php else: ?>
                            <span style="color: #10b981;"><?= e(__('Free')) ?></span>
                        <?php endif; ?>
                    </td>
                </tr>
                <tr style="border-top: 2px solid var(--border-color); font-size: 1.05rem;">
                    <td colspan="4" class="text-right" style="font-weight: 700; color: #0f172a;"><?= e(__('Grand Total:')) ?></td>
                    <td class="text-right" style="font-weight: 700; color: #0f172a;"><?= get_setting($db, 'currency_symbol', 'SAR') . ' ' . number_format($order['total_amount'], 2) ?></td>
                </tr>
            </tfoot>
        </table>
    </div>
</div>

<!-- UPDATE STATUS MODAL -->
<div class="modal-overlay" id="modal-update-status" tabindex="-1" role="dialog" aria-hidden="true">
    <div class="modal-dialog" role="document">
        <form method="POST" action="" class="modal-content">
            <input type="hidden" name="csrf_token" value="<?= csrf_token() ?>">
            <input type="hidden" name="action" value="update_status">
            <input type="hidden" name="order_id" id="modal_order_id" value="">
            
            <div class="modal-header">
                <h3 class="modal-title"><?= e(__('Update Order')) ?> <span id="modal_order_number"></span></h3>
                <button type="button" class="modal-close" aria-label="<?= e(__('Close')) ?>" onclick="closeModal('modal-update-status')">
                    <i class="fa-solid fa-xmark"></i>
                </button>
            </div>
            
            <div class="modal-body">
                <div class="form-group">
                    <label for="new_status"><?= e(__('Order Status')) ?></label>
                    <select name="new_status" id="new_status" class="form-control" required>
                          <?php foreach(array_unique(array_merge(["New","Ready","Out For Delivery","Delivered","Cancelled"], [$order["current_status"]])) as $st): ?>
                              <option value="<?= $st ?>"><?= e(translate_status($st)) ?></option>
                          <?php endforeach; ?>
                      </select>
                </div>
                
                <div class="form-group" style="margin-top:16px;">
                    <label for="new_payment_status"><?= e(__('Payment Status')) ?></label>
                    <select name="new_payment_status" id="new_payment_status" class="form-control" required>
                          <?php foreach(array_unique(array_merge(["pending", "paid"], [$order["payment_status"]])) as $ps): ?>
                              <option value="<?= $ps ?>"><?= e(is_rtl() ? translate_status($ps) : ucfirst(str_replace("_", " ", $ps))) ?></option>
                          <?php endforeach; ?>
                      </select>
                </div>
            </div>
            
            <div class="modal-footer">
                <button type="button" class="btn btn-outline" onclick="closeModal('modal-update-status')"><?= e(__('Cancel')) ?></button>
                <button type="submit" class="btn btn-primary"><?= e(__('Save & Sync')) ?></button>
            </div>
        </form>
    </div>
</div>

<!-- UPDATE PAYMENT MODAL -->
<div class="modal-overlay" id="modal-update-payment" tabindex="-1" role="dialog" aria-hidden="true">
    <div class="modal-dialog modal-sm" role="document">
        <form method="POST" action="" class="modal-content">
            <input type="hidden" name="csrf_token" value="<?= csrf_token() ?>">
            <input type="hidden" name="action" value="update_payment_status">
            <input type="hidden" name="order_id" value="<?= (int)$order['id'] ?>">
            
            <div class="modal-header">
                <h3 class="modal-title" style="display: flex; align-items: center; gap: 8px;">
                    <i class="fa-solid fa-credit-card" style="color: var(--primary);"></i> <?= e(__('Update Payment Status')) ?>
                </h3>
                <button type="button" class="modal-close" aria-label="<?= e(__('Close')) ?>" onclick="closeModal('modal-update-payment')">
                    <i class="fa-solid fa-xmark"></i>
                </button>
            </div>
            
            <div class="modal-body" style="padding: 20px 24px;">
                <p style="margin: 0 0 16px; font-size: 14px; color: var(--text-main);">
                    <?= str_replace(':order', '<strong>#' . e($order['order_number']) . '</strong>', e(__('Select payment status for order :order:'))) ?>
                </p>
                <div class="form-group">
                    <label for="detail_payment_status" style="display: block; margin-bottom: 6px; font-size: 13px; font-weight: 500;"><?= e(__('Payment Status')) ?></label>
                    <select name="new_payment_status" id="detail_payment_status" class="form-control" style="width: 100%; padding: 8px 12px; border: 1px solid var(--border-color); border-radius: 6px; font-size: 14px;" required>
                        <option value="paid" <?= $order['payment_status'] === 'paid' ? 'selected' : '' ?>><?= e(__('Paid')) ?></option>
                        <option value="pending" <?= $order['payment_status'] === 'pending' ? 'selected' : '' ?>><?= e(__('Pending')) ?></option>
                        <option value="refunded" <?= in_array($order['payment_status'], ['refunded', 'partially_refunded']) ? 'selected' : '' ?>><?= e(__('Refunded')) ?></option>
                        <option value="failed" <?= $order['payment_status'] === 'failed' ? 'selected' : '' ?>><?= e(__('Failed')) ?></option>
                    </select>
                </div>
            </div>
            
            <div class="modal-footer" style="display: flex; justify-content: flex-end; gap: 8px;">
                <button type="button" class="btn btn-outline" onclick="closeModal('modal-update-payment')"><?= e(__('Cancel')) ?></button>
                <button type="submit" class="btn btn-primary"><i class="fa-solid fa-check"></i> <?= e(__('Save & Sync')) ?></button>
            </div>
        </form>
    </div>
</div>

<script>
// Open Status Modal
document.querySelectorAll('.btn-update-status').forEach(btn => {
    btn.addEventListener('click', function() {
        document.getElementById('modal_order_id').value = this.dataset.id;
        document.getElementById('modal_order_number').innerText = this.dataset.number;
        document.getElementById('new_status').value = this.dataset.status;
        
        let paymentStatus = this.dataset.payment;
        const paymentSelect = document.getElementById('new_payment_status');
        if([...paymentSelect.options].some(o => o.value === paymentStatus)) {
            paymentSelect.value = paymentStatus;
        } else {
            paymentSelect.value = 'pending';
        }
        
        document.getElementById('modal-update-status').classList.add('show');
    });
});

// Auto-switch payment to Paid when Delivered is selected
document.getElementById('new_status')?.addEventListener('change', function() {
    if (this.value === 'Delivered') {
        const paySel = document.getElementById('new_payment_status');
        if (paySel) paySel.value = 'paid';
    }
});

function closeModal(id) {
    document.getElementById(id)?.classList.remove('show');
}

// Close on backdrop click
document.querySelectorAll('.modal-overlay').forEach(m => {
    m.addEventListener('click', function(e) {
        if (e.target === this) closeModal(this.id);
    });
});
</script>


<!-- Modal: Change Branch -->
<div id="modal-change-branch" style="display: none; position: fixed; inset: 0; background: rgba(0,0,0,0.5); z-index: 9999; align-items: center; justify-content: center;"
     onclick="if(event.target===this) this.style.display='none'">
    <div class="card" style="width: 100%; max-width: 460px; margin: 20px; box-shadow: 0 20px 25px -5px rgba(0,0,0,0.1);">
        <div class="card-header" style="display: flex; justify-content: space-between; align-items: center;">
            <h3 style="margin: 0; font-size: 1.1rem; font-weight: 600;"><i class="fa-solid fa-code-branch" style="margin-inline-end: 7px; color: #6366f1;"></i><?= e(__('Reassign Branch')) ?></h3>
            <button type="button" onclick="document.getElementById('modal-change-branch').style.display='none'" style="background: none; border: none; font-size: 1.25rem; cursor: pointer; color: #94a3b8;">&times;</button>
        </div>
        <form method="POST">
            <div class="card-body">
                <input type="hidden" name="csrf_token" value="<?= csrf_token() ?>">
                <input type="hidden" name="action" value="update_branch">
                <input type="hidden" name="order_id" value="<?= $order['id'] ?>">

                <?php if (!empty($order['leajlak_order_id'])): ?>
                <div style="background: #fffbeb; border: 1px solid #fcd34d; border-inline-start: 4px solid #f59e0b; border-radius: 6px; padding: 10px 14px; margin-bottom: 14px; font-size: 0.82rem; color: #92400e;">
                    <strong><i class="fa-solid fa-triangle-exclamation"></i> <?= e(__('Heads up:')) ?></strong>
                    <?= str_replace(':future', '<em>' . e(__('future')) . '</em>', e(__('This order is already dispatched to Leajlak. Reassigning the branch only affects :future status changes (e.g. a re-dispatch). The active Leajlak order will not be automatically updated.'))) ?>
                </div>
                <?php else: ?>
                <div style="background: #f0fdf4; border: 1px solid #86efac; border-inline-start: 4px solid #22c55e; border-radius: 6px; padding: 10px 14px; margin-bottom: 14px; font-size: 0.82rem; color: #166534;">
                    <strong><i class="fa-solid fa-circle-info"></i> <?= e(__('Note:')) ?></strong>
                    <?= str_replace([':status', ':shop_id'], ['<strong>' . e(translate_status('Ready')) . '</strong>', '<strong>' . e(__("new branch's Shop ID")) . '</strong>'], e(__('When status is changed to :status, the order will be dispatched to Leajlak using the :shop_id — the driver will pick up from that branch.'))) ?>
                </div>
                <?php endif; ?>

                <div class="form-group" style="margin-bottom: 12px;">
                    <label for="new_branch_id" style="display: block; margin-bottom: 6px; font-size: 0.9rem; font-weight: 500;"><?= e(__('Select New Branch')) ?></label>
                    <select name="new_branch_id" id="new_branch_id" class="form-control" style="width: 100%; padding: 8px 12px; border: 1px solid #cbd5e1; border-radius: 6px;" required>
                        <option value=""><?= e(__('-- Choose Branch --')) ?></option>
                        <?php foreach ($allBranches as $b): 
                            $isShopInactive = !empty($b['leajlak_shop_id']) && in_array((int)$b['leajlak_shop_id'], $leajlakInactiveShopIds);
                        ?>
                            <option value="<?= $b['id'] ?>" <?= $order['assigned_branch_id'] == $b['id'] ? 'selected' : '' ?>>
                                <?= e($b['branch_name']) ?> <?= !empty($b['leajlak_shop_id']) ? '(' . e(__('Shop #')) . e($b['leajlak_shop_id']) . ($isShopInactive ? ' - ⚠️ ' . e(__('Inactive in Leajlak')) : ' - ' . e(__('Active'))) . ')' : '⚠ ' . e(__('No Leajlak ID')) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div style="margin-top: 14px; padding: 10px; background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 6px;">
                    <label style="display: flex; align-items: center; gap: 8px; cursor: pointer; font-size: 0.85rem; font-weight: 500; color: #1e293b; margin: 0;">
                        <input type="checkbox" name="dispatch_immediately" value="1" <?= $order['current_status'] === 'Ready' ? 'checked' : '' ?> style="width: 16px; height: 16px;">
                        <span><?= str_replace(':id', '<strong>#' . e($nextDispatchId) . '</strong>', e(__('Immediately dispatch order to Leajlak as :id'))) ?></span>
                    </label>
                </div>
            </div>
            <div class="card-footer" style="display: flex; justify-content: flex-end; gap: 8px; padding: 12px 16px; background: #f8fafc; border-top: 1px solid #e2e8f0;">
                <button type="button" class="btn btn-outline" onclick="document.getElementById('modal-change-branch').style.display='none'"><?= e(__('Cancel')) ?></button>
                <button type="submit" class="btn btn-primary"><i class="fa-solid fa-check" style="margin-inline-end: 5px;"></i><?= e(__('Save Branch')) ?></button>
            </div>
        </form>
    </div>
</div>

<script>
(function() {
    let lastUpdatedAt = <?= json_encode((string)$order['updated_at']) ?>;
    let lastLeajlakStatus = <?= json_encode((string)($order['leajlak_status'] ?? '')) ?>;
    let lastStatus = <?= json_encode((string)$order['current_status']) ?>;
    let lastPayment = <?= json_encode((string)$order['payment_status']) ?>;
    const orderId = <?= (int)$order['id'] ?>;

    function checkLiveStatus() {
        if (document.hidden) return;

        // Skip if a modal is open
        const statusModal = document.getElementById('modal-update-status');
        const paymentModal = document.getElementById('modal-update-payment');
        const branchModal = document.getElementById('modal-change-branch');
        if ((statusModal && statusModal.classList.contains('show')) || 
            (paymentModal && paymentModal.classList.contains('show')) || 
            (branchModal && (branchModal.style.display === 'flex' || branchModal.style.display === 'block'))) {
            return;
        }

        fetch('order_details.php?id=' + orderId + '&ajax_status=1', {
            headers: { 'X-Requested-With': 'XMLHttpRequest' }
        })
        .then(res => res.json())
        .then(data => {
            if (data && data.updated_at) {
                if (data.updated_at !== lastUpdatedAt || 
                    data.leajlak_status !== lastLeajlakStatus || 
                    data.current_status !== lastStatus || 
                    data.payment_status !== lastPayment) {
                    window.location.reload();
                }
            }
        })
        .catch(() => {});
    }

    setInterval(checkLiveStatus, 8000);
})();
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>







