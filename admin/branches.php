<?php
/**
 * admin/branches.php
 * Full CRUD for Branches:
 *  - List with search + pagination
 *  - Add / Edit via modal (POST-Redirect-GET)
 *  - Toggle Active / Inactive
 *  - Soft-delete with referential-integrity guard
 *  - Assign branch manager from dropdown
 *  - Activity logging on every mutation
 */
require_once __DIR__ . '/../core/bootstrap.php';
Auth::requireRole('super_admin', '../login.php');

$db = Database::getConnection();

/* ──────────────────────────────────────────────────────────
   POST HANDLER  (all mutations land here, then redirect)
────────────────────────────────────────────────────────── */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (!csrf_verify($_POST['csrf_token'] ?? null)) {
        flash('error', __('Security token mismatch. Please try again.'));
        header('Location: branches.php');
        exit;
    }

    $action = $_POST['action'] ?? '';

    /* ── ADD / EDIT ── */
    if ($action === 'add' || $action === 'edit') {
        $id          = isset($_POST['id']) ? (int) $_POST['id'] : 0;
        $branchName  = trim($_POST['branch_name'] ?? '');
        $branchCode  = strtoupper(trim($_POST['branch_code'] ?? ''));
        $shopifyLocId = !empty($_POST['shopify_location_id']) ? (int)$_POST['shopify_location_id'] : null;
        $leajlakShopId = trim($_POST['leajlak_shop_id'] ?? '');
        $address     = trim($_POST['address'] ?? '');
        $phone       = trim($_POST['phone'] ?? '');
        $email       = trim($_POST['email'] ?? '');
        $latitude    = !empty($_POST['latitude']) ? (float) $_POST['latitude'] : null;
        $longitude   = !empty($_POST['longitude']) ? (float) $_POST['longitude'] : null;
        $status      = ($_POST['status'] ?? 'active') === 'inactive' ? 'inactive' : 'active';
        $managerId   = !empty($_POST['branch_manager_id']) ? (int) $_POST['branch_manager_id'] : null;

        if ($branchName === '' || $branchCode === '') {
            flash('error', __('Branch name and code are required.'));
            header('Location: branches.php');
            exit;
        }


        // --- Auto-Create Shop in Leajlak if no ID provided ---
        if (empty($leajlakShopId)) {
            $leajlakSvc = new LeajlakService($db);
            $res = $leajlakSvc->createShop(
                $branchName, 
                $address ?: 'Jeddah, SA', 
                'Branch Manager', 
                $phone ?: '96600000000', 
                $email ?: 'shop@sheeralateen.com'
            );
            
            if ($res['success'] && !empty($res['shop_id'])) {
                $leajlakShopId = $res['shop_id'];
                flash('success', __('Leajlak Shop automatically created with ID: :id', [':id' => $leajlakShopId]));
            } else {
                // We won't block the branch creation, just show a warning.
                flash('warning', __('Branch created, but failed to auto-create Leajlak Shop: :error', [':error' => $res['error'] ?? __('Unknown Error')]));
            }
        }
        
        if ($action === 'add') {
            try {
                $stmt = $db->prepare("
                    INSERT INTO branches
                        (branch_name, branch_code, shopify_location_id, leajlak_shop_id, address, latitude, longitude, phone, email, branch_manager_id, status)
                    VALUES
                        (:name, :code, :shopify_loc, :leajlak_shop, :addr, :lat, :lng, :phone, :email, :mgr, :status)
                ");
                $stmt->execute([
                    ':name'   => $branchName,
                    ':code'   => $branchCode,
                    ':shopify_loc' => $shopifyLocId,
                    ':leajlak_shop' => $leajlakShopId ?: null,
                    ':addr'   => $address ?: null,
                    ':phone'  => $phone   ?: null,
                    ':email'  => $email   ?: null,
                    ':mgr'    => $managerId,
                    ':status' => $status,
                ]);
                $newId = (int) $db->lastInsertId();
                
                // Sync users.branch_id
                if ($managerId) {
                    $db->prepare("UPDATE users SET branch_id = :id WHERE id = :mgr")->execute([':id' => $newId, ':mgr' => $managerId]);
                }
                
                ActivityLogger::log(
                    (int) $_SESSION['user_id'],
                    'branch_created',
                    "Branch '{$branchName}' ({$branchCode}) was created.",
                    $newId
                );
                flash('success', __("Branch ':name' created successfully.", [':name' => $branchName]));
            } catch (PDOException $e) {
                if ($e->getCode() === '23000') {
                    flash('error', __("Branch code ':code' already exists. Please use a unique code.", [':code' => $branchCode]));
                } else {
                    flash('error', __('An error occurred. Please try again.'));
                }
            }
        } else {
            try {
                $stmt = $db->prepare("
                    UPDATE branches
                    SET branch_name = :name,
                        branch_code = :code,
                        shopify_location_id = :shopify_loc,
                        leajlak_shop_id = :leajlak_shop,
                        address     = :addr,
                        phone       = :phone,
                        email       = :email,
                        branch_manager_id = :mgr,
                        status      = :status
                    WHERE id = :id AND deleted_at IS NULL
                ");
                $stmt->execute([
                    ':name'   => $branchName,
                    ':code'   => $branchCode,
                    ':shopify_loc' => $shopifyLocId,
                    ':leajlak_shop' => $leajlakShopId ?: null,
                    ':addr'   => $address ?: null,
                    ':phone'  => $phone   ?: null,
                    ':email'  => $email   ?: null,
                    ':mgr'    => $managerId,
                    ':status' => $status,
                    ':id'     => $id,
                ]);
                
                // Sync users.branch_id: Clear old manager for this branch, set new manager
                $db->prepare("UPDATE users SET branch_id = NULL WHERE branch_id = :id")->execute([':id' => $id]);
                if ($managerId) {
                    $db->prepare("UPDATE users SET branch_id = :id WHERE id = :mgr")->execute([':id' => $id, ':mgr' => $managerId]);
                }
                
                ActivityLogger::log(
                    (int) $_SESSION['user_id'],
                    'branch_updated',
                    "Branch '{$branchName}' (ID {$id}) was updated.",
                    $id
                );
                flash('success', __("Branch ':name' updated successfully.", [':name' => $branchName]));
            } catch (PDOException $e) {
                if ($e->getCode() === '23000') {
                    flash('error', __("Branch code ':code' already exists. Please use a unique code.", [':code' => $branchCode]));
                } else {
                    flash('error', __('An error occurred. Please try again.'));
                }
            }
        }

    /* ── TOGGLE STATUS ── */
    } elseif ($action === 'toggle_status') {
        $id        = (int) ($_POST['id'] ?? 0);
        $newStatus = ($_POST['new_status'] ?? 'active') === 'active' ? 'active' : 'inactive';

        $db->prepare("UPDATE branches SET status = :status WHERE id = :id AND deleted_at IS NULL")
           ->execute([':status' => $newStatus, ':id' => $id]);

        $logAction  = $newStatus === 'active' ? 'branch_activated' : 'branch_deactivated';
        $logDesc    = "Branch ID {$id} was set to '{$newStatus}'.";
        ActivityLogger::log((int) $_SESSION['user_id'], $logAction, $logDesc, $id);
        flash('success', __('Branch status changed to :status.', [':status' => translate_status(ucfirst($newStatus))]));

    /* ── DELETE (soft, with integrity guard) ── */
    } elseif ($action === 'delete') {
        $id = (int) ($_POST['id'] ?? 0);

        // 1. Managers assigned to this branch
        $mgrCount = (int) $db->prepare("SELECT COUNT(*) FROM users WHERE branch_id = :id AND deleted_at IS NULL")
            ->execute([':id' => $id]) ? $db->query("SELECT FOUND_ROWS()")->fetchColumn() : 0;
        $mgrStmt = $db->prepare("SELECT COUNT(*) FROM users WHERE branch_id = :id AND deleted_at IS NULL");
        $mgrStmt->execute([':id' => $id]);
        $mgrCount = (int) $mgrStmt->fetchColumn();

        // 2. Orders assigned to this branch
        $ordStmt = $db->prepare("SELECT COUNT(*) FROM orders WHERE assigned_branch_id = :id AND deleted_at IS NULL");
        $ordStmt->execute([':id' => $id]);
        $ordCount = (int) $ordStmt->fetchColumn();

        // 3. Historical activity logs referencing this branch
        $logStmt = $db->prepare("SELECT COUNT(*) FROM activity_logs WHERE branch_id = :id");
        $logStmt->execute([':id' => $id]);
        $logCount = (int) $logStmt->fetchColumn();

        $reasons = [];
        if ($mgrCount > 0) $reasons[] = __(':count assigned manager(s)', [':count' => $mgrCount]);
        if ($ordCount > 0) $reasons[] = __(':count linked order(s)', [':count' => $ordCount]);
        if ($logCount > 0) $reasons[] = __('historical activity records');

        if (!empty($reasons)) {
            flash('error',
                __('This branch cannot be deleted because it is referenced by: :reasons. Please <strong>deactivate</strong> the branch instead to preserve historical data integrity.', [':reasons' => implode(', ', $reasons)])
            );
        } else {
            $db->prepare("UPDATE branches SET deleted_at = NOW() WHERE id = :id")
               ->execute([':id' => $id]);
            ActivityLogger::log(
                (int) $_SESSION['user_id'],
                'branch_deleted',
                "Branch ID {$id} was permanently removed."
            );
            flash('success', __('Branch deleted successfully.'));
        }
    }

    header('Location: branches.php');
    exit;
}

/* ──────────────────────────────────────────────────────────
   GET HANDLER  (list + search + pagination)
────────────────────────────────────────────────────────── */
$search  = trim($_GET['q'] ?? '');
$page    = max(1, (int) ($_GET['page'] ?? 1));
$perPage = 15;
$offset  = ($page - 1) * $perPage;

$where  = 'b.deleted_at IS NULL';
$params = [];
if ($search !== '') {
    $where          .= ' AND (b.branch_name LIKE :q1 OR b.branch_code LIKE :q2 OR b.email LIKE :q3)';
    $params[':q1']   = '%' . $search . '%';
    $params[':q2']   = '%' . $search . '%';
    $params[':q3']   = '%' . $search . '%';
}

$countStmt = $db->prepare("SELECT COUNT(*) FROM branches b WHERE {$where}");
$countStmt->execute($params);
$totalRows  = (int) $countStmt->fetchColumn();
$totalPages = max(1, (int) ceil($totalRows / $perPage));
$page       = min($page, $totalPages);
$offset     = ($page - 1) * $perPage;

$listStmt = $db->prepare("
    SELECT b.*, u.name AS manager_name
    FROM   branches b
    LEFT JOIN users u ON b.branch_manager_id = u.id AND u.deleted_at IS NULL
    WHERE  {$where}
    ORDER  BY b.created_at DESC
    LIMIT  {$perPage} OFFSET {$offset}
");
$listStmt->execute($params);
$branches = $listStmt->fetchAll();

// Active managers for dropdown (include currently assigned one even if inactive)
$managers = $db->query("
    SELECT id, name, status FROM users
    WHERE role = 'branch_manager' AND deleted_at IS NULL
    ORDER BY name
")->fetchAll();

// Summary counts for page sub-title
$totalBranches  = (int) $db->query("SELECT COUNT(*) FROM branches WHERE deleted_at IS NULL")->fetchColumn();
$activeBranches = (int) $db->query("SELECT COUNT(*) FROM branches WHERE status='active' AND deleted_at IS NULL")->fetchColumn();

$flashSuccess = get_flash('success');
$flashError   = get_flash('error');
$pageTitle    = __('Branches');

require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/includes/sidebar.php';
require_once __DIR__ . '/includes/topbar.php';
?>

<div class="page-header">
    <div>
        <h1 class="page-title"><?= e(__('Branches')) ?></h1>
        <p class="page-subtitle">
            <?= e(__(':total branch(es) total — :active active. Manage locations, managers and status.', [':total' => $totalBranches, ':active' => $activeBranches])) ?>
        </p>
    </div>
    <div class="page-actions">
        <button class="btn btn-primary" onclick="openModal('addBranchModal')" id="btn-add-branch">
            <i class="fa-solid fa-plus"></i> <?= e(__('Add Branch')) ?>
        </button>
    </div>
</div>

<?php if ($flashSuccess): ?>
<div class="alert alert-success" id="flash-success">
    <i class="fa-solid fa-check-circle"></i>
    <?= $flashSuccess ?>
</div>
<?php endif; ?>

<?php if ($flashError): ?>
<div class="alert alert-danger" id="flash-error">
    <i class="fa-solid fa-triangle-exclamation"></i>
    <?= $flashError ?>
</div>
<?php endif; ?>

<!-- Search Bar -->
<div class="card" style="margin-bottom: 20px;">
    <div class="card-body" style="padding: 14px 24px;">
        <form method="GET" action="branches.php" class="search-form">
            <div class="input-group">
                <i class="fa-solid fa-search"></i>
                <input type="text"
                       name="q"
                       id="search-input"
                       value="<?= e($search) ?>"
                       placeholder="<?= e(__('Search by name, code or email…')) ?>"
                       class="form-control">
            </div>
            <button type="submit" class="btn btn-primary" id="btn-search"><?= e(__('Search')) ?></button>
            <span id="clear-btn-wrapper">
                <?php if ($search): ?>
                <a href="branches.php" class="btn btn-outline" id="btn-clear"><?= e(__('Clear')) ?></a>
                <?php endif; ?>
            </span>
        </form>
    </div>
</div>

<!-- Branches Table -->
<div class="card">
    <div class="card-header">
        <h2 class="card-title"><?= e(__('All Branches')) ?></h2>
        <span class="text-muted" id="result-count" style="font-size:13px;"><?= e(__(':count result(s)', [':count' => $totalRows])) ?></span>
    </div>
    <div class="table-responsive">
        <table class="table" id="branches-table">
            <thead>
                <tr>
                    <th>#</th>
                    <th><?= e(__('Branch Name')) ?></th>
                    <th><?= e(__('Code / Shopify Loc')) ?></th>
                    <th><?= e(__('Manager')) ?></th>
                    <th><?= e(__('Contact')) ?></th>
                    <th><?= e(__('Status')) ?></th>
                    <th><?= e(__('Created')) ?></th>
                    <th><?= e(__('Actions')) ?></th>
                </tr>
            </thead>
            <tbody>
            <?php if (empty($branches)): ?>
                <tr>
                    <td colspan="8" class="empty-state">
                        <i class="fa-solid fa-store"></i>
                        <?php if ($search): ?>
                            <?= __('No branches found for <strong>:search</strong>.', [':search' => e($search)]) ?>
                        <?php else: ?>
                            <?= e(__('No branches found.')) ?>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php else: ?>
                <?php foreach ($branches as $branch): ?>
                <tr>
                    <td><?= $branch['id'] ?></td>
                    <td>
                        <strong><?= e($branch['branch_name']) ?></strong>
                        <?php if ($branch['address']): ?>
                        <br><small class="text-muted"><?= e($branch['address']) ?></small>
                        <?php endif; ?>
                    </td>
                    <td>
                        <code style="background:var(--bg-main);padding:2px 8px;border-radius:4px;font-size:12px;"><?= e($branch['branch_code']) ?></code>
                        <?php if ($branch['shopify_location_id']): ?>
                        <br><small class="text-muted" style="font-size: 11px;">Shopify: <?= e($branch['shopify_location_id']) ?></small>
                        <?php endif; ?>
                    </td>
                    <td>
                        <?php if ($branch['manager_name']): ?>
                            <i class="fa-solid fa-user" style="color:var(--text-muted);font-size:11px;margin-inline-end:4px;"></i>
                            <?= e($branch['manager_name']) ?>
                        <?php else: ?>
                            <span class="text-muted" style="font-size:12px;"><?= e(__('Unassigned')) ?></span>
                        <?php endif; ?>
                    </td>
                    <td>
                        <?= $branch['phone'] ? e($branch['phone']) : '<span class="text-muted">—</span>' ?>
                        <?php if ($branch['email']): ?>
                        <br><small class="text-muted"><?= e($branch['email']) ?></small>
                        <?php endif; ?>
                    </td>
                    <td>
                        <span class="status <?= e($branch['status']) ?>"><?= e(translate_status(ucfirst($branch['status']))) ?></span>
                    </td>
                    <td><small class="text-muted"><?= date('d M Y', strtotime($branch['created_at'])) ?></small></td>
                    <td>
                        <div class="action-btns">
                            <!-- Edit -->
                            <button class="btn btn-sm btn-outline"
                                    onclick="editBranch(<?= htmlspecialchars(json_encode($branch), ENT_QUOTES) ?>)"
                                    title="<?= e(__('Edit Branch')) ?>"
                                    id="edit-branch-<?= $branch['id'] ?>">
                                <i class="fa-solid fa-pen-to-square"></i>
                            </button>

                            <!-- Toggle Status -->
                            <form method="POST" action="branches.php" style="display:inline;" id="toggle-form-<?= $branch['id'] ?>">
                                <input type="hidden" name="csrf_token" value="<?= csrf_token() ?>">
                                <input type="hidden" name="action" value="toggle_status">
                                <input type="hidden" name="id" value="<?= $branch['id'] ?>">
                                <input type="hidden" name="new_status" value="<?= $branch['status'] === 'active' ? 'inactive' : 'active' ?>">
                                <button type="submit"
                                        class="btn btn-sm <?= $branch['status'] === 'active' ? 'btn-warning' : 'btn-success' ?>"
                                        title="<?= e($branch['status'] === 'active' ? __('Deactivate') : __('Activate')) ?>"
                                        id="toggle-btn-<?= $branch['id'] ?>">
                                    <i class="fa-solid fa-<?= $branch['status'] === 'active' ? 'toggle-off' : 'toggle-on' ?>"></i>
                                </button>
                            </form>

                            <!-- Delete -->
                            <button class="btn btn-sm btn-danger"
                                    onclick="confirmDelete(<?= $branch['id'] ?>, '<?= addslashes(e($branch['branch_name'])) ?>')"
                                    title="<?= e(__('Delete Branch')) ?>"
                                    id="delete-branch-<?= $branch['id'] ?>">
                                <i class="fa-solid fa-trash"></i>
                            </button>
                        </div>
                    </td>
                </tr>
                <?php endforeach; ?>
            <?php endif; ?>
            </tbody>
            </table>
    </div>

    <!-- Pagination -->
    <?php if ($totalPages > 1): ?>
    <div class="pagination-wrapper" id="pagination">
        <?php if ($page > 1): ?>
        <a href="?page=<?= $page - 1 ?><?= $search ? '&q=' . urlencode($search) : '' ?>"
           class="page-btn" id="page-prev">&laquo; <?= e(__('Previous')) ?></a>
        <?php endif; ?>

        <?php for ($i = 1; $i <= $totalPages; $i++): ?>
        <a href="?page=<?= $i ?><?= $search ? '&q=' . urlencode($search) : '' ?>"
           class="page-btn <?= $i === $page ? 'active' : '' ?>"
           id="page-<?= $i ?>"><?= $i ?></a>
        <?php endfor; ?>

        <?php if ($page < $totalPages): ?>
        <a href="?page=<?= $page + 1 ?><?= $search ? '&q=' . urlencode($search) : '' ?>"
           class="page-btn" id="page-next"><?= e(__('Next')) ?> &raquo;</a>
        <?php endif; ?>
    </div>
    <?php endif; ?>
</div>

<!-- ═══════════════════════════════════════════════════════
     MODALS
════════════════════════════════════════════════════════ -->

<!-- Add Branch Modal -->
<div id="addBranchModal" class="modal-overlay" style="display:none;" role="dialog" aria-modal="true" aria-labelledby="add-modal-title">
    <div class="modal-dialog">
        <div class="modal-header">
            <h3 id="add-modal-title"><?= e(__('Add New Branch')) ?></h3>
            <button class="modal-close" onclick="closeModal('addBranchModal')" aria-label="<?= e(__('Close')) ?>">&times;</button>
        </div>
        <form method="POST" action="branches.php" id="add-branch-form">
            <input type="hidden" name="csrf_token" value="<?= csrf_token() ?>">
            <input type="hidden" name="action" value="add">
            <div class="modal-body">
                <div class="form-grid">
                    <div class="form-group">
                        <label for="add_branch_name"><?= e(__('Branch Name')) ?> <span class="required">*</span></label>
                        <input type="text" name="branch_name" id="add_branch_name" class="form-control" required>
                    </div>
                    <div class="form-group">
                        <label for="add_branch_code"><?= e(__('Branch Code')) ?> <span class="required">*</span></label>
                        <input type="text" name="branch_code" id="add_branch_code" class="form-control" required placeholder="<?= e(__('e.g. MAIN01')) ?>" style="text-transform:uppercase;">
                    </div>
                    <div class="form-group" style="display: none;">
                        <label for="add_shopify_location_id"><?= e(__('Shopify Location ID')) ?></label>
                        <input type="number" name="shopify_location_id" id="add_shopify_location_id" class="form-control" placeholder="<?= e(__('e.g. 123456789')) ?>">
                    </div>
                    <div class="form-group">
                        <label for="add_leajlak_shop_id"><?= e(__('Leajlak Shop ID')) ?></label>
                        <input type="text" name="leajlak_shop_id" id="add_leajlak_shop_id" class="form-control" placeholder="<?= e(__('e.g. 821017856')) ?>">
                    </div>
                    <div class="form-group full-width">
                        <label for="add_address"><?= e(__('Address')) ?></label>
                        <textarea name="address" id="add_address" class="form-control" rows="2"></textarea>
                    </div>
                    <div class="form-group">
                        <label for="add_latitude"><?= e(__('Latitude')) ?></label>
                        <input type="text" name="latitude" id="add_latitude" class="form-control" placeholder="<?= e(__('e.g. 21.5433')) ?>">
                    </div>
                    <div class="form-group">
                        <label for="add_longitude"><?= e(__('Longitude')) ?></label>
                        <input type="text" name="longitude" id="add_longitude" class="form-control" placeholder="<?= e(__('e.g. 39.1728')) ?>">
                    </div>
                    <div class="form-group">
                        <label for="add_phone"><?= e(__('Phone')) ?></label>
                        <input type="text" name="phone" id="add_phone" class="form-control">
                    </div>
                    <div class="form-group">
                        <label for="add_email"><?= e(__('Email')) ?></label>
                        <input type="email" name="email" id="add_email" class="form-control">
                    </div>
                    <div class="form-group">
                        <label for="add_manager_id"><?= e(__('Assign Manager')) ?></label>
                        <select name="branch_manager_id" id="add_manager_id" class="form-control">
                            <option value="">— <?= e(__('Unassigned')) ?> —</option>
                            <?php foreach ($managers as $m): ?>
                            <option value="<?= $m['id'] ?>"><?= e($m['name']) ?> <?= $m['status'] === 'inactive' ? '(' . e(translate_status('Inactive')) . ')' : '' ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label for="add_status"><?= e(__('Status')) ?></label>
                        <select name="status" id="add_status" class="form-control">
                            <option value="active"><?= e(translate_status('Active')) ?></option>
                            <option value="inactive"><?= e(translate_status('Inactive')) ?></option>
                        </select>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline" onclick="closeModal('addBranchModal')"><?= e(__('Cancel')) ?></button>
                <button type="submit" class="btn btn-primary" id="btn-create-branch">
                    <i class="fa-solid fa-plus"></i> <?= e(__('Create Branch')) ?>
                </button>
            </div>
        </form>
    </div>
</div>

<!-- Edit Branch Modal -->
<div id="editBranchModal" class="modal-overlay" style="display:none;" role="dialog" aria-modal="true" aria-labelledby="edit-modal-title">
    <div class="modal-dialog">
        <div class="modal-header">
            <h3 id="edit-modal-title"><?= e(__('Edit Branch')) ?></h3>
            <button class="modal-close" onclick="closeModal('editBranchModal')" aria-label="<?= e(__('Close')) ?>">&times;</button>
        </div>
        <form method="POST" action="branches.php" id="edit-branch-form">
            <input type="hidden" name="csrf_token" value="<?= csrf_token() ?>">
            <input type="hidden" name="action" value="edit">
            <input type="hidden" name="id" id="edit_id">
            <div class="modal-body">
                <div class="form-grid">
                    <div class="form-group">
                        <label for="edit_branch_name"><?= e(__('Branch Name')) ?> <span class="required">*</span></label>
                        <input type="text" name="branch_name" id="edit_branch_name" class="form-control" required>
                    </div>
                    <div class="form-group">
                        <label for="edit_branch_code"><?= e(__('Branch Code')) ?> <span class="required">*</span></label>
                        <input type="text" name="branch_code" id="edit_branch_code" class="form-control" required style="text-transform:uppercase;">
                    </div>
                    <div class="form-group" style="display: none;">
                        <label for="edit_shopify_location_id"><?= e(__('Shopify Location ID')) ?></label>
                        <input type="number" name="shopify_location_id" id="edit_shopify_location_id" class="form-control">
                    </div>
                    <div class="form-group">
                        <label for="edit_leajlak_shop_id"><?= e(__('Leajlak Shop ID')) ?></label>
                        <input type="text" name="leajlak_shop_id" id="edit_leajlak_shop_id" class="form-control">
                    </div>
                    <div class="form-group full-width">
                        <label for="edit_address"><?= e(__('Address')) ?></label>
                        <textarea name="address" id="edit_address" class="form-control" rows="2"></textarea>
                    </div>
                    <div class="form-group">
                        <label for="edit_latitude"><?= e(__('Latitude')) ?></label>
                        <input type="text" name="latitude" id="edit_latitude" class="form-control">
                    </div>
                    <div class="form-group">
                        <label for="edit_longitude"><?= e(__('Longitude')) ?></label>
                        <input type="text" name="longitude" id="edit_longitude" class="form-control">
                    </div>
                    <div class="form-group">
                        <label for="edit_phone"><?= e(__('Phone')) ?></label>
                        <input type="text" name="phone" id="edit_phone" class="form-control">
                    </div>
                    <div class="form-group">
                        <label for="edit_email"><?= e(__('Email')) ?></label>
                        <input type="email" name="email" id="edit_email" class="form-control">
                    </div>
                    <div class="form-group">
                        <label for="edit_manager_id"><?= e(__('Assign Manager')) ?></label>
                        <select name="branch_manager_id" id="edit_manager_id" class="form-control">
                            <option value="">— <?= e(__('Unassigned')) ?> —</option>
                            <?php foreach ($managers as $m): ?>
                            <option value="<?= $m['id'] ?>"><?= e($m['name']) ?> <?= $m['status'] === 'inactive' ? '(' . e(translate_status('Inactive')) . ')' : '' ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label for="edit_status"><?= e(__('Status')) ?></label>
                        <select name="status" id="edit_status" class="form-control">
                            <option value="active"><?= e(translate_status('Active')) ?></option>
                            <option value="inactive"><?= e(translate_status('Inactive')) ?></option>
                        </select>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline" onclick="closeModal('editBranchModal')"><?= e(__('Cancel')) ?></button>
                <button type="submit" class="btn btn-primary" id="btn-save-branch">
                    <i class="fa-solid fa-floppy-disk"></i> <?= e(__('Save Changes')) ?>
                </button>
            </div>
        </form>
    </div>
</div>

<!-- Delete Confirm Modal -->
<div id="deleteModal" class="modal-overlay" style="display:none;" role="dialog" aria-modal="true" aria-labelledby="delete-modal-title">
    <div class="modal-dialog modal-sm">
        <div class="modal-header">
            <h3 id="delete-modal-title"><?= e(__('Confirm Delete')) ?></h3>
            <button class="modal-close" onclick="closeModal('deleteModal')" aria-label="<?= e(__('Close')) ?>">&times;</button>
        </div>
        <div class="modal-body">
            <p style="font-size:15px;"><?= __('Are you sure you want to delete :name?', [':name' => '<strong id="delete_name_display"></strong>']) ?></p>
            <div class="alert alert-warning" style="margin-top:14px;margin-bottom:0;">
                <i class="fa-solid fa-circle-info"></i>
                <?= __('If this branch has linked managers, orders, or activity history, deletion will be blocked and you will be asked to <strong>deactivate</strong> it instead.') ?>
            </div>
        </div>
        <div class="modal-footer">
            <form method="POST" action="branches.php" id="delete-branch-form">
                <input type="hidden" name="csrf_token" value="<?= csrf_token() ?>">
                <input type="hidden" name="action" value="delete">
                <input type="hidden" name="id" id="delete_id_input">
                <button type="button" class="btn btn-outline" onclick="closeModal('deleteModal')"><?= e(__('Cancel')) ?></button>
                <button type="submit" class="btn btn-danger" id="btn-confirm-delete">
                    <i class="fa-solid fa-trash"></i> <?= e(__('Delete')) ?>
                </button>
            </form>
        </div>
    </div>
</div>

<script>
/* Modal helpers */
function openModal(id) {
    document.getElementById(id).style.display = 'flex';
    document.body.style.overflow = 'hidden';
}
function closeModal(id) {
    document.getElementById(id).style.display = 'none';
    document.body.style.overflow = '';
}

/* Close on overlay click */
document.querySelectorAll('.modal-overlay').forEach(el => {
    el.addEventListener('click', function(e) {
        if (e.target === this) closeModal(this.id);
    });
});

/* Close on Escape */
document.addEventListener('keydown', e => {
    if (e.key === 'Escape') {
        document.querySelectorAll('.modal-overlay').forEach(m => {
            if (m.style.display !== 'none') closeModal(m.id);
        });
    }
});

/* Populate edit modal */
function editBranch(data) {
    document.getElementById('edit_id').value           = data.id;
    document.getElementById('edit_branch_name').value  = data.branch_name;
    document.getElementById('edit_branch_code').value  = data.branch_code;
    document.getElementById('edit_shopify_location_id').value = data.shopify_location_id || '';
    document.getElementById('edit_leajlak_shop_id').value = data.leajlak_shop_id || '';
    document.getElementById('edit_address').value      = data.address || '';
    document.getElementById('edit_latitude').value     = data.latitude || '';
    document.getElementById('edit_longitude').value    = data.longitude || '';
    document.getElementById('edit_phone').value        = data.phone   || '';
    document.getElementById('edit_email').value        = data.email   || '';
    document.getElementById('edit_status').value       = data.status;
    document.getElementById('edit_manager_id').value   = data.branch_manager_id || '';
    openModal('editBranchModal');
}

/* Populate delete confirm modal */
function confirmDelete(id, name) {
    document.getElementById('delete_id_input').value        = id;
    document.getElementById('delete_name_display').textContent = name;
    openModal('deleteModal');
}

/* Auto-uppercase branch code inputs */
['add_branch_code','edit_branch_code'].forEach(function(id) {
    const el = document.getElementById(id);
    if (el) el.addEventListener('input', () => el.value = el.value.toUpperCase());
});

/* Auto-dismiss flash messages after 5s */
setTimeout(() => {
    ['flash-success','flash-error'].forEach(id => {
        const el = document.getElementById(id);
        if (el) el.style.transition = 'opacity 0.5s', el.style.opacity = '0',
            setTimeout(() => el.remove(), 500);
    });
}, 5000);


// Live search for branches table
const searchInput = document.getElementById('search-input');
if (searchInput) {
    let debounceTimer;
    searchInput.addEventListener('input', function() {
        clearTimeout(debounceTimer);
        const query = this.value;
        
        debounceTimer = setTimeout(() => {
            const url = new URL(window.location.href);
            if (query.trim() === '') {
                url.searchParams.delete('q');
            } else {
                url.searchParams.set('q', query.trim());
            }
            url.searchParams.set('page', 1);
            
            window.history.pushState({}, '', url);

            const tableContainer = document.querySelector('.table-responsive');
            if (tableContainer) tableContainer.style.opacity = '0.5';

            fetch(url, { credentials: 'same-origin', cache: 'no-store' })
                .then(res => {
                    if (!res.ok) throw new Error('HTTP ' + res.status);
                    return res.text();
                })
                .then(html => {
                    if (tableContainer) tableContainer.style.opacity = '1';
                    
                    const parser = new DOMParser();
                    const doc = parser.parseFromString(html, 'text/html');
                    
                    const newTableContainer = doc.querySelector('.table-responsive');
                    if (newTableContainer && tableContainer) {
                        tableContainer.innerHTML = newTableContainer.innerHTML;
                    }
                    
                    const currentCount = document.getElementById('result-count');
                    const newCount = doc.getElementById('result-count');
                    if (currentCount && newCount) {
                        currentCount.innerHTML = newCount.innerHTML;
                    }

                    const currentClear = document.getElementById('clear-btn-wrapper');
                    const newClear = doc.getElementById('clear-btn-wrapper');
                    if (currentClear && newClear) {
                        currentClear.innerHTML = newClear.innerHTML;
                    }
                    
                    const currentPagination = document.querySelector('.pagination-wrapper');
                    const newPagination = doc.querySelector('.pagination-wrapper');
                    
                    if (currentPagination && newPagination) {
                        currentPagination.innerHTML = newPagination.innerHTML;
                    } else if (currentPagination && !newPagination) {
                        currentPagination.remove();
                    } else if (!currentPagination && newPagination && tableContainer) {
                        tableContainer.parentElement.appendChild(newPagination);
                    }
                })
                .catch(err => {
                    console.error('Search failed:', err);
                    if (tableContainer) tableContainer.style.opacity = '1';
                });
        }, 300);
    });
}
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>






