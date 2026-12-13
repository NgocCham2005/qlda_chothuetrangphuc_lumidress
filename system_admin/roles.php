<?php
require_once 'admin_check.php';

$adminId = (int)$_SESSION['system_admin']['id'];

// Chỉ Quản trị viên (role_id = 1) được quản lý phân quyền
$stmt = $conn->prepare("
    SELECT role_id
    FROM admin_roles
    WHERE admin_id = ?
    LIMIT 1
");
$stmt->bind_param('i', $adminId);
$stmt->execute();
$currentRole = $stmt->get_result()->fetch_assoc();

if ((int)($currentRole['role_id'] ?? 0) !== 1) {
    http_response_code(403);
    exit('Bạn không có quyền truy cập chức năng này.');
}

// CSRF token
if (empty($_SESSION['system_admin_roles_csrf'])) {
    $_SESSION['system_admin_roles_csrf'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['system_admin_roles_csrf'];

$success = '';
$error = '';
$activeTab = in_array($_GET['tab'] ?? '', ['permissions', 'accounts', 'roles'], true) ? $_GET['tab'] : 'permissions';
$selectedRoleId = (int)($_GET['role_id'] ?? 0);

/**
 * Nhóm quyền theo module nghiệp vụ cho giao diện dễ theo dõi
 */
function group_permissions(array $permissions): array {
    $groups = [
        'dashboard' => ['title' => 'Tổng quan & Báo cáo',   'icon' => 'fa-chart-pie',       'items' => []],
        'costumes'  => ['title' => 'Trang phục & Danh mục', 'icon' => 'fa-shirt',           'items' => []],
        'rentals'   => ['title' => 'Phiếu thuê & Thanh toán','icon' => 'fa-file-signature', 'items' => []],
        'customers' => ['title' => 'Khách hàng & Đánh giá', 'icon' => 'fa-users',           'items' => []],
        'system'    => ['title' => 'Quản trị hệ thống',     'icon' => 'fa-shield-halved',   'items' => []],
    ];

    foreach ($permissions as $p) {
        $name = $p['name'] ?? '';
        if (str_starts_with($name, 'dashboard.') || str_starts_with($name, 'reports.')) {
            $groups['dashboard']['items'][] = $p;
        } elseif (str_starts_with($name, 'costumes.') || str_starts_with($name, 'categories.')) {
            $groups['costumes']['items'][] = $p;
        } elseif (str_starts_with($name, 'rentals.') || str_starts_with($name, 'payments.')) {
            $groups['rentals']['items'][] = $p;
        } elseif (str_starts_with($name, 'customers.') || str_starts_with($name, 'reviews.')) {
            $groups['customers']['items'][] = $p;
        } else {
            $groups['system']['items'][] = $p;
        }
    }

    return array_filter($groups, fn($g) => !empty($g['items']));
}

// Xử lý POST
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (
            !isset($_POST['csrf_token']) ||
            !hash_equals($csrfToken, $_POST['csrf_token'])
        ) {
            throw new Exception('Yêu cầu không hợp lệ. Vui lòng tải lại trang.');
        }

        $action = $_POST['action'] ?? '';

        // 1. LƯU PHÂN QUYỀN CHO VAI TRÒ
        if ($action === 'save_role_permissions') {
            $roleId = (int)($_POST['role_id'] ?? 0);
            $selectedRoleId = $roleId;
            $activeTab = 'permissions';

            $roleStmt = $conn->prepare("SELECT id, name FROM roles WHERE id = ? LIMIT 1");
            $roleStmt->bind_param('i', $roleId);
            $roleStmt->execute();
            $roleRow = $roleStmt->get_result()->fetch_assoc();
            if (!$roleRow) {
                throw new Exception('Không tìm thấy vai trò cần phân quyền.');
            }

            $rawPermIds = $_POST['permission_ids'] ?? [];
            $permIds = [];
            if (is_array($rawPermIds)) {
                foreach ($rawPermIds as $pid) {
                    $pid = (int)$pid;
                    if ($pid > 0) {
                        $permIds[$pid] = $pid;
                    }
                }
            }

            // Nếu là Quản trị viên (id=1), luôn giữ các quyền cốt lõi để tránh tự khóa hệ thống
            if ($roleId === 1) {
                $coreRes = $conn->query("
                    SELECT id FROM permissions
                    WHERE name IN ('dashboard.view', 'admins.manage', 'activity_logs.view')
                ");
                while ($cr = $coreRes->fetch_assoc()) {
                    $cid = (int)$cr['id'];
                    $permIds[$cid] = $cid;
                }
            }

            // Xác thực các permission_id tồn tại trong DB
            $validPermIds = [];
            if (!empty($permIds)) {
                $inList = implode(',', array_map('intval', array_values($permIds)));
                $vRes = $conn->query("SELECT id FROM permissions WHERE id IN ({$inList})");
                while ($vr = $vRes->fetch_assoc()) {
                    $validPermIds[] = (int)$vr['id'];
                }
            }

            $conn->begin_transaction();
            try {
                $del = $conn->prepare("DELETE FROM roles_permissions WHERE role_id = ?");
                $del->bind_param('i', $roleId);
                $del->execute();

                if (!empty($validPermIds)) {
                    $ins = $conn->prepare("INSERT INTO roles_permissions (role_id, permission_id) VALUES (?, ?)");
                    foreach ($validPermIds as $pid) {
                        $ins->bind_param('ii', $roleId, $pid);
                        $ins->execute();
                    }
                }

                $conn->commit();
                log_activity(
                    $conn,
                    $adminId,
                    'SAVE_ROLE_PERMISSIONS',
                    "Cập nhật phân quyền cho vai trò '{$roleRow['name']}' (" . count($validPermIds) . " quyền)."
                );
                $success = "Đã lưu phân quyền cho vai trò \"{$roleRow['name']}\" (" . count($validPermIds) . " quyền).";
            } catch (Throwable $e) {
                $conn->rollback();
                throw $e;
            }
        }

        // 2. GÁN VAI TRÒ CHO TÀI KHOẢN NHÂN VIÊN
        elseif ($action === 'assign_user_role') {
            $activeTab = 'accounts';
            $targetAdminId = (int)($_POST['target_admin_id'] ?? 0);
            $newRoleId = (int)($_POST['role_id'] ?? 0);

            if ($targetAdminId <= 0 || $newRoleId <= 0) {
                throw new Exception('Vui lòng chọn tài khoản và vai trò hợp lệ.');
            }

            $admStmt = $conn->prepare("
                SELECT a.id, a.fullname, a.username, a.status, ar.role_id AS current_role_id
                FROM admins a
                LEFT JOIN admin_roles ar ON ar.admin_id = a.id
                WHERE a.id = ?
                LIMIT 1
            ");
            $admStmt->bind_param('i', $targetAdminId);
            $admStmt->execute();
            $targetAdmin = $admStmt->get_result()->fetch_assoc();
            if (!$targetAdmin) {
                throw new Exception('Không tìm thấy tài khoản nhân viên.');
            }

            $roleStmt = $conn->prepare("SELECT id, name FROM roles WHERE id = ? LIMIT 1");
            $roleStmt->bind_param('i', $newRoleId);
            $roleStmt->execute();
            $targetRole = $roleStmt->get_result()->fetch_assoc();
            if (!$targetRole) {
                throw new Exception('Vai trò được chọn không tồn tại.');
            }

            if ($targetAdminId === $adminId && $newRoleId !== 1) {
                throw new Exception('Bạn không thể tự hạ vai trò Quản trị viên của tài khoản đang sử dụng.');
            }

            if ((int)($targetAdmin['current_role_id'] ?? 0) === 1 && $newRoleId !== 1 && (int)$targetAdmin['status'] === 1) {
                $chkLast = $conn->prepare("
                    SELECT COUNT(*) AS total
                    FROM admins a
                    JOIN admin_roles ar ON ar.admin_id = a.id
                    WHERE ar.role_id = 1 AND a.status = 1 AND a.id <> ?
                ");
                $chkLast->bind_param('i', $targetAdminId);
                $chkLast->execute();
                if ((int)$chkLast->get_result()->fetch_assoc()['total'] === 0) {
                    throw new Exception('Không thể đổi vai trò của Quản trị viên cuối cùng đang hoạt động.');
                }
            }

            $conn->begin_transaction();
            try {
                $del = $conn->prepare("DELETE FROM admin_roles WHERE admin_id = ?");
                $del->bind_param('i', $targetAdminId);
                $del->execute();

                $ins = $conn->prepare("INSERT INTO admin_roles (admin_id, role_id) VALUES (?, ?)");
                $ins->bind_param('ii', $targetAdminId, $newRoleId);
                $ins->execute();

                $conn->commit();
                log_activity(
                    $conn,
                    $adminId,
                    'ASSIGN_ROLE',
                    "Gán vai trò '{$targetRole['name']}' cho tài khoản {$targetAdmin['fullname']} ({$targetAdmin['username']})."
                );
                $success = "Đã cập nhật vai trò \"{$targetRole['name']}\" cho tài khoản {$targetAdmin['fullname']}.";
            } catch (Throwable $e) {
                $conn->rollback();
                throw $e;
            }
        }

        // 3. TẠO VAI TRÒ MỚI
        elseif ($action === 'create_role') {
            $activeTab = 'roles';
            $roleName = trim($_POST['role_name'] ?? '');
            $roleDesc = trim($_POST['role_description'] ?? '');

            if ($roleName === '') {
                throw new Exception('Vui lòng nhập tên vai trò.');
            }
            if (mb_strlen($roleName) > 50 || mb_strlen($roleDesc) > 255) {
                throw new Exception('Tên vai trò hoặc mô tả vượt quá độ dài cho phép.');
            }

            $chk = $conn->prepare("SELECT id FROM roles WHERE name = ? LIMIT 1");
            $chk->bind_param('s', $roleName);
            $chk->execute();
            if ($chk->get_result()->num_rows > 0) {
                throw new Exception('Tên vai trò đã tồn tại.');
            }

            $ins = $conn->prepare("INSERT INTO roles (name, description) VALUES (?, ?)");
            $ins->bind_param('ss', $roleName, $roleDesc);
            $ins->execute();
            $newId = $conn->insert_id;

            // Mặc định gán quyền dashboard.view cho vai trò mới tạo để có thể vào trang tổng quan
            $dash = $conn->query("SELECT id FROM permissions WHERE name = 'dashboard.view' LIMIT 1")->fetch_assoc();
            if ($dash) {
                $dashId = (int)$dash['id'];
                $rp = $conn->prepare("INSERT IGNORE INTO roles_permissions (role_id, permission_id) VALUES (?, ?)");
                $rp->bind_param('ii', $newId, $dashId);
                $rp->execute();
            }

            log_activity($conn, $adminId, 'CREATE_ROLE', "Tạo vai trò mới: {$roleName} (ID #{$newId}).");
            $selectedRoleId = $newId;
            $success = "Đã tạo vai trò mới \"{$roleName}\".";
        }

        // 4. CẬP NHẬT THÔNG TIN VAI TRÒ
        elseif ($action === 'update_role') {
            $activeTab = 'roles';
            $roleId = (int)($_POST['role_id'] ?? 0);
            $roleName = trim($_POST['role_name'] ?? '');
            $roleDesc = trim($_POST['role_description'] ?? '');

            if ($roleId <= 0 || $roleName === '') {
                throw new Exception('Thông tin vai trò không hợp lệ.');
            }
            if (mb_strlen($roleName) > 50 || mb_strlen($roleDesc) > 255) {
                throw new Exception('Tên vai trò hoặc mô tả vượt quá độ dài cho phép.');
            }

            $chk = $conn->prepare("SELECT id FROM roles WHERE name = ? AND id <> ? LIMIT 1");
            $chk->bind_param('si', $roleName, $roleId);
            $chk->execute();
            if ($chk->get_result()->num_rows > 0) {
                throw new Exception('Tên vai trò đã tồn tại.');
            }

            $upd = $conn->prepare("UPDATE roles SET name = ?, description = ? WHERE id = ?");
            $upd->bind_param('ssi', $roleName, $roleDesc, $roleId);
            $upd->execute();

            log_activity($conn, $adminId, 'UPDATE_ROLE', "Cập nhật vai trò ID #{$roleId}: {$roleName}.");
            $success = "Đã cập nhật thông tin vai trò \"{$roleName}\".";
        }

        // 5. XÓA VAI TRÒ
        elseif ($action === 'delete_role') {
            $activeTab = 'roles';
            $roleId = (int)($_POST['role_id'] ?? 0);

            if ($roleId <= 0) {
                throw new Exception('Vai trò không hợp lệ.');
            }
            if ($roleId === 1) {
                throw new Exception('Không thể xóa vai trò Quản trị viên mặc định của hệ thống.');
            }

            $roleStmt = $conn->prepare("SELECT id, name FROM roles WHERE id = ? LIMIT 1");
            $roleStmt->bind_param('i', $roleId);
            $roleStmt->execute();
            $roleRow = $roleStmt->get_result()->fetch_assoc();
            if (!$roleRow) {
                throw new Exception('Không tìm thấy vai trò cần xóa.');
            }

            $cntStmt = $conn->prepare("SELECT COUNT(*) AS total FROM admin_roles WHERE role_id = ?");
            $cntStmt->bind_param('i', $roleId);
            $cntStmt->execute();
            if ((int)$cntStmt->get_result()->fetch_assoc()['total'] > 0) {
                throw new Exception('Vai trò đang có tài khoản sử dụng, vui lòng chuyển tài khoản sang vai trò khác trước khi xóa.');
            }

            $conn->begin_transaction();
            try {
                $delRp = $conn->prepare("DELETE FROM roles_permissions WHERE role_id = ?");
                $delRp->bind_param('i', $roleId);
                $delRp->execute();

                $delRole = $conn->prepare("DELETE FROM roles WHERE id = ?");
                $delRole->bind_param('i', $roleId);
                $delRole->execute();

                $conn->commit();
                log_activity($conn, $adminId, 'DELETE_ROLE', "Xóa vai trò '{$roleRow['name']}' (ID #{$roleId}).");
                $success = "Đã xóa vai trò \"{$roleRow['name']}\".";
            } catch (Throwable $e) {
                $conn->rollback();
                throw $e;
            }
        } else {
            throw new Exception('Thao tác không hợp lệ.');
        }
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
}

// Dữ liệu hiển thị
$roles = $conn->query("
    SELECT
        r.*,
        COUNT(DISTINCT ar.admin_id) AS total_users,
        COUNT(DISTINCT rp.permission_id) AS total_permissions
    FROM roles r
    LEFT JOIN admin_roles ar ON ar.role_id = r.id
    LEFT JOIN roles_permissions rp ON rp.role_id = r.id
    GROUP BY r.id, r.name, r.description
    ORDER BY r.id ASC
")->fetch_all(MYSQLI_ASSOC);

if ($selectedRoleId <= 0 && !empty($roles)) {
    $selectedRoleId = (int)$roles[0]['id'];
}
$selectedRole = null;
foreach ($roles as $r) {
    if ((int)$r['id'] === $selectedRoleId) {
        $selectedRole = $r;
        break;
    }
}
if (!$selectedRole && !empty($roles)) {
    $selectedRole = $roles[0];
    $selectedRoleId = (int)$selectedRole['id'];
}

$permissions = $conn->query("
    SELECT id, name, description
    FROM permissions
    ORDER BY id ASC
")->fetch_all(MYSQLI_ASSOC);
$groupedPermissions = group_permissions($permissions);

// Map toàn bộ roles_permissions để render checkbox & ma trận so sánh
$rolePermMap = [];
$rpRes = $conn->query("SELECT role_id, permission_id FROM roles_permissions");
while ($rp = $rpRes->fetch_assoc()) {
    $rolePermMap[(int)$rp['role_id']][(int)$rp['permission_id']] = true;
}
$currentRolePerms = $rolePermMap[$selectedRoleId] ?? [];

// Danh sách tài khoản kèm vai trò hiện tại và số quyền
$accounts = $conn->query("
    SELECT
        a.id,
        a.fullname,
        a.username,
        a.status,
        a.created_at,
        r.id AS role_id,
        r.name AS role_name,
        COUNT(rp.permission_id) AS perm_count
    FROM admins a
    LEFT JOIN admin_roles ar ON ar.admin_id = a.id
    LEFT JOIN roles r ON r.id = ar.role_id
    LEFT JOIN roles_permissions rp ON rp.role_id = r.id
    GROUP BY a.id, a.fullname, a.username, a.status, a.created_at, r.id, r.name
    ORDER BY a.id ASC
")->fetch_all(MYSQLI_ASSOC);

$totalRoles = count($roles);
$totalPerms = count($permissions);
$assignedAccounts = 0;
$unassignedAccounts = 0;
foreach ($accounts as $acc) {
    if ((int)($acc['role_id'] ?? 0) > 0) {
        $assignedAccounts++;
    } else {
        $unassignedAccounts++;
    }
}
?>
<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Quản lý phân quyền - Lumi Dress</title>
    <link rel="icon" href="../assets/images/favicon.svg" type="image/svg+xml">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">
    <link rel="stylesheet" href="../assets/css/system-admin.css?v=<?= time() ?>">
</head>
<body>

<!-- SIDEBAR -->
<aside class="system-sidebar">
    <a href="admins.php" class="system-brand">
        <img src="../assets/images/logo-white.svg" alt="Lumi Dress">
    </a>

    <nav class="system-nav">
        <a href="admins.php" class="system-nav-item">
            <i class="fas fa-users-cog"></i>
            <span>Quản lý tài khoản</span>
        </a>

        <a href="roles.php" class="system-nav-item active">
            <i class="fas fa-user-shield"></i>
            <span>Quản lý phân quyền</span>
        </a>

        <a href="activity_logs.php" class="system-nav-item">
            <i class="fas fa-clipboard-list"></i>
            <span>Quản lý nhật ký hệ thống</span>
        </a>
    </nav>

    <div class="system-sidebar-user">
        <div class="system-avatar">
            <i class="fas fa-user-shield"></i>
        </div>

        <div class="system-user-info">
            <strong><?= htmlspecialchars($_SESSION['system_admin']['fullname']) ?></strong>
            <span>Quản trị viên</span>
        </div>

        <a href="logout.php" class="system-logout" title="Đăng xuất">
            <i class="fas fa-right-from-bracket"></i>
        </a>
    </div>
</aside>

<!-- MAIN CONTENT -->
<main class="system-main">
    <div class="system-content">

        <div class="system-page-head">
            <div>
                <h3 class="system-heading">Quản lý phân quyền</h3>
                <p class="system-subtitle">
                    Thiết lập quyền hạn cho từng vai trò, gán vai trò cho nhân sự và kiểm soát phạm vi truy cập trên hệ thống.
                </p>
            </div>
            <div class="system-head-actions">
                <button type="button" class="btn-system-primary" data-bs-toggle="modal" data-bs-target="#roleModal" onclick="openRoleModal()">
                    <i class="fas fa-plus"></i> Tạo vai trò mới
                </button>
            </div>
        </div>

        <?php if ($success): ?>
            <div class="alert alert-success">
                <i class="fas fa-check-circle me-2"></i>
                <?= htmlspecialchars($success) ?>
            </div>
        <?php endif; ?>

        <?php if ($error): ?>
            <div class="alert alert-danger">
                <i class="fas fa-exclamation-circle me-2"></i>
                <?= htmlspecialchars($error) ?>
            </div>
        <?php endif; ?>

        <!-- KPI TỔNG QUAN -->
        <div class="log-kpi-grid">
            <div class="log-kpi-card">
                <div class="log-kpi-icon violet">
                    <i class="fas fa-user-shield"></i>
                </div>
                <div class="log-kpi-info">
                    <small>Vai trò hệ thống</small>
                    <strong><?= number_format($totalRoles) ?></strong>
                    <span>Nhóm quyền hiện có</span>
                </div>
            </div>

            <div class="log-kpi-card">
                <div class="log-kpi-icon blue">
                    <i class="fas fa-key"></i>
                </div>
                <div class="log-kpi-info">
                    <small>Quyền chức năng</small>
                    <strong><?= number_format($totalPerms) ?></strong>
                    <span>Trên <?= count($groupedPermissions) ?> phân hệ nghiệp vụ</span>
                </div>
            </div>

            <div class="log-kpi-card">
                <div class="log-kpi-icon green">
                    <i class="fas fa-user-check"></i>
                </div>
                <div class="log-kpi-info">
                    <small>Tài khoản đã phân quyền</small>
                    <strong><?= number_format($assignedAccounts) ?></strong>
                    <span>Đang có vai trò hợp lệ</span>
                </div>
            </div>

            <div class="log-kpi-card">
                <div class="log-kpi-icon amber">
                    <i class="fas fa-user-clock"></i>
                </div>
                <div class="log-kpi-info">
                    <small>Chưa phân vai trò</small>
                    <strong><?= number_format($unassignedAccounts) ?></strong>
                    <span><?= $unassignedAccounts === 0 ? 'Tất cả đã gán vai trò' : 'Cần gán vai trò để truy cập' ?></span>
                </div>
            </div>
        </div>

        <!-- TABS NGANG -->
        <div class="account-tabs">
            <button type="button"
                    class="account-tab <?= $activeTab === 'permissions' ? 'active' : '' ?>"
                    id="tabPermissions"
                    onclick="switchRoleTab('permissions')">
                <i class="fas fa-sliders me-2"></i>
                Phân quyền theo vai trò
            </button>

            <button type="button"
                    class="account-tab <?= $activeTab === 'accounts' ? 'active' : '' ?>"
                    id="tabAccounts"
                    onclick="switchRoleTab('accounts')">
                <i class="fas fa-users-gear me-2"></i>
                Gán vai trò nhân viên (<?= count($accounts) ?>)
            </button>

            <button type="button"
                    class="account-tab <?= $activeTab === 'roles' ? 'active' : '' ?>"
                    id="tabRoles"
                    onclick="switchRoleTab('roles')">
                <i class="fas fa-layer-group me-2"></i>
                Vai trò &amp; Danh mục quyền
            </button>
        </div>

        <!-- TAB 1: PHÂN QUYỀN THEO VAI TRÒ -->
        <div id="panelPermissions" class="tab-content-panel <?= $activeTab === 'permissions' ? 'active' : '' ?>">

            <!-- Chọn vai trò -->
            <div class="role-selector-grid">
                <?php foreach ($roles as $r):
                    $isSelected = ((int)$r['id'] === $selectedRoleId);
                ?>
                    <a href="roles.php?tab=permissions&role_id=<?= (int)$r['id'] ?>"
                       class="role-select-card <?= $isSelected ? 'active' : '' ?>">
                        <div class="role-select-card-top">
                            <strong><?= htmlspecialchars($r['name']) ?></strong>
                            <?php if ((int)$r['id'] === 1): ?>
                                <span class="badge bg-primary">Hệ thống</span>
                            <?php endif; ?>
                        </div>
                        <p><?= htmlspecialchars($r['description'] ?: 'Chưa có mô tả vai trò.') ?></p>
                        <div class="role-select-meta">
                            <span><i class="fas fa-key me-1"></i> <?= (int)$r['total_permissions'] ?> quyền</span>
                            <span><i class="fas fa-users me-1"></i> <?= (int)$r['total_users'] ?> nhân sự</span>
                        </div>
                    </a>
                <?php endforeach; ?>
            </div>

            <?php if ($selectedRole): ?>
                <form method="POST" action="roles.php?tab=permissions&role_id=<?= (int)$selectedRole['id'] ?>" class="card shadow-sm mb-4">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                    <input type="hidden" name="action" value="save_role_permissions">
                    <input type="hidden" name="role_id" value="<?= (int)$selectedRole['id'] ?>">

                    <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
                        <div>
                            <h5 class="mb-0 fw-bold" style="font-size:18px;">
                                <i class="fas fa-user-shield me-2"></i>
                                Thiết lập quyền cho vai trò: <?= htmlspecialchars($selectedRole['name']) ?>
                            </h5>
                            <?php if ((int)$selectedRole['id'] === 1): ?>
                                <small class="text-muted">Các quyền cốt lõi của Quản trị viên hệ thống được giữ mặc định để đảm bảo an toàn vận hành.</small>
                            <?php endif; ?>
                        </div>
                        <div class="d-flex gap-2 flex-wrap">
                            <button type="button" class="btn btn-sm btn-light border" onclick="toggleAllPerms(true)">
                                <i class="fas fa-check-double me-1"></i> Chọn tất cả
                            </button>
                            <button type="button" class="btn btn-sm btn-light border" onclick="toggleAllPerms(false)">
                                <i class="fas fa-xmark me-1"></i> Bỏ chọn tất cả
                            </button>
                            <button type="submit" class="btn btn-sm btn-create-account">
                                <i class="fas fa-floppy-disk me-1"></i> Lưu phân quyền
                            </button>
                        </div>
                    </div>

                    <div class="card-body">
                        <div class="perm-groups-grid">
                            <?php foreach ($groupedPermissions as $gKey => $group): ?>
                                <div class="perm-group-box">
                                    <div class="perm-group-head">
                                        <strong>
                                            <i class="fas <?= htmlspecialchars($group['icon']) ?>"></i>
                                            <?= htmlspecialchars($group['title']) ?>
                                        </strong>
                                        <button type="button"
                                                class="btn btn-sm btn-link text-decoration-none p-0 fw-semibold"
                                                style="color:#5B51A6;font-size:12px;"
                                                onclick="toggleGroupPerms('<?= htmlspecialchars($gKey) ?>')">
                                            Chọn/Bỏ nhóm
                                        </button>
                                    </div>
                                    <div class="perm-group-body" data-perm-group="<?= htmlspecialchars($gKey) ?>">
                                        <?php foreach ($group['items'] as $perm):
                                            $pid = (int)$perm['id'];
                                            $checked = isset($currentRolePerms[$pid]);
                                            $isCoreAdmin = ((int)$selectedRole['id'] === 1 && in_array($perm['name'], ['dashboard.view', 'admins.manage', 'activity_logs.view'], true));
                                        ?>
                                            <label class="perm-check-item">
                                                <input type="checkbox"
                                                       class="perm-checkbox"
                                                       name="permission_ids[]"
                                                       value="<?= $pid ?>"
                                                       <?= ($checked || $isCoreAdmin) ? 'checked' : '' ?>
                                                       <?= $isCoreAdmin ? 'data-locked="1"' : '' ?>>
                                                <span class="perm-check-item-text">
                                                    <strong>
                                                        <?= htmlspecialchars($perm['description'] ?: $perm['name']) ?>
                                                        <?php if ($isCoreAdmin): ?>
                                                            <i class="fas fa-lock text-muted ms-1" style="font-size:11px;" title="Quyền cốt lõi"></i>
                                                        <?php endif; ?>
                                                    </strong>
                                                    <code><?= htmlspecialchars($perm['name']) ?></code>
                                                </span>
                                            </label>
                                        <?php endforeach; ?>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>

                        <div class="mt-4 d-flex justify-content-end">
                            <button type="submit" class="btn btn-create-account">
                                <i class="fas fa-floppy-disk me-1"></i>
                                Lưu phân quyền cho "<?= htmlspecialchars($selectedRole['name']) ?>"
                            </button>
                        </div>
                    </div>
                </form>
            <?php endif; ?>

            <!-- MA TRẬN SO SÁNH QUYỀN GIỮA CÁC VAI TRÒ -->
            <div class="card shadow-sm">
                <div class="card-header">
                    <h5 class="mb-0 fw-bold" style="font-size:18px;">
                        <i class="fas fa-table-cells me-2"></i>
                        Ma trận đối chiếu quyền giữa các vai trò
                    </h5>
                </div>
                <div class="card-body">
                    <div class="table-responsive">
                        <table class="table table-bordered table-hover align-middle mb-0">
                            <thead class="table-light">
                                <tr>
                                    <th>Quyền chức năng</th>
                                    <th>Mã quyền</th>
                                    <?php foreach ($roles as $r): ?>
                                        <th class="text-center"><?= htmlspecialchars($r['name']) ?></th>
                                    <?php endforeach; ?>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($permissions as $perm): ?>
                                    <tr>
                                        <td class="fw-semibold"><?= htmlspecialchars($perm['description'] ?: $perm['name']) ?></td>
                                        <td><code><?= htmlspecialchars($perm['name']) ?></code></td>
                                        <?php foreach ($roles as $r):
                                            $has = isset($rolePermMap[(int)$r['id']][(int)$perm['id']]);
                                        ?>
                                            <td class="text-center">
                                                <?php if ($has): ?>
                                                    <span class="matrix-check yes" title="Được phép"><i class="fas fa-check"></i></span>
                                                <?php else: ?>
                                                    <span class="matrix-check no" title="Không có quyền"><i class="fas fa-minus"></i></span>
                                                <?php endif; ?>
                                            </td>
                                        <?php endforeach; ?>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>

        <!-- TAB 2: GÁN VAI TRÒ CHO TÀI KHOẢN -->
        <div id="panelAccounts" class="tab-content-panel <?= $activeTab === 'accounts' ? 'active' : '' ?>">
            <div class="card shadow-sm">
                <div class="card-header">
                    <h5 class="mb-0 fw-bold" style="font-size:18px;">
                        <i class="fas fa-users-gear me-2"></i>
                        Phân vai trò cho tài khoản nhân viên
                    </h5>
                </div>
                <div class="card-body">
                    <div class="table-responsive">
                        <table class="table table-bordered table-hover align-middle mb-0">
                            <thead class="table-light">
                                <tr>
                                    <th class="text-center" style="width:70px;">ID</th>
                                    <th>Họ và tên</th>
                                    <th>Tên đăng nhập</th>
                                    <th class="text-center">Trạng thái</th>
                                    <th>Vai trò hiện tại</th>
                                    <th class="text-center">Số quyền</th>
                                    <th style="width:320px;">Đổi vai trò</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($accounts as $acc): ?>
                                    <tr>
                                        <td class="text-center fw-semibold text-muted">#<?= (int)$acc['id'] ?></td>
                                        <td>
                                            <strong><?= htmlspecialchars($acc['fullname']) ?></strong>
                                            <?php if ((int)$acc['id'] === $adminId): ?>
                                                <span class="badge bg-info text-dark ms-1">Bạn</span>
                                            <?php endif; ?>
                                        </td>
                                        <td><code>@<?= htmlspecialchars($acc['username']) ?></code></td>
                                        <td class="text-center">
                                            <?php if ((int)$acc['status'] === 1): ?>
                                                <span class="badge bg-success">Đang hoạt động</span>
                                            <?php else: ?>
                                                <span class="badge bg-danger">Đã khóa</span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <?php if (!empty($acc['role_name'])): ?>
                                                <span class="log-role-tag"><?= htmlspecialchars($acc['role_name']) ?></span>
                                            <?php else: ?>
                                                <span class="badge bg-warning text-dark">Chưa phân quyền</span>
                                            <?php endif; ?>
                                        </td>
                                        <td class="text-center">
                                            <span class="badge bg-light text-dark border"><?= (int)$acc['perm_count'] ?> quyền</span>
                                        </td>
                                        <td>
                                            <form method="POST" action="roles.php?tab=accounts" class="d-flex gap-2 align-items-center">
                                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                                                <input type="hidden" name="action" value="assign_user_role">
                                                <input type="hidden" name="target_admin_id" value="<?= (int)$acc['id'] ?>">
                                                <select name="role_id" class="form-select form-select-sm" <?= ((int)$acc['id'] === $adminId) ? 'disabled' : '' ?>>
                                                    <?php foreach ($roles as $r): ?>
                                                        <option value="<?= (int)$r['id'] ?>" <?= ((int)($acc['role_id'] ?? 0) === (int)$r['id']) ? 'selected' : '' ?>>
                                                            <?= htmlspecialchars($r['name']) ?>
                                                        </option>
                                                    <?php endforeach; ?>
                                                </select>
                                                <?php if ((int)$acc['id'] === $adminId): ?>
                                                    <span class="text-muted small text-nowrap">Đang đăng nhập</span>
                                                <?php else: ?>
                                                    <button type="submit" class="btn btn-sm btn-create-account text-nowrap">
                                                        <i class="fas fa-check me-1"></i> Lưu
                                                    </button>
                                                <?php endif; ?>
                                            </form>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>

        <!-- TAB 3: QUẢN LÝ VAI TRÒ & DANH MỤC QUYỀN -->
        <div id="panelRoles" class="tab-content-panel <?= $activeTab === 'roles' ? 'active' : '' ?>">
            <div class="card shadow-sm mb-4">
                <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
                    <h5 class="mb-0 fw-bold" style="font-size:18px;">
                        <i class="fas fa-layer-group me-2"></i>
                        Danh sách vai trò trong hệ thống
                    </h5>
                    <button type="button" class="btn btn-sm btn-create-account" data-bs-toggle="modal" data-bs-target="#roleModal" onclick="openRoleModal()">
                        <i class="fas fa-plus me-1"></i> Thêm vai trò
                    </button>
                </div>
                <div class="card-body">
                    <div class="table-responsive">
                        <table class="table table-bordered table-hover align-middle mb-0">
                            <thead class="table-light">
                                <tr>
                                    <th class="text-center" style="width:70px;">ID</th>
                                    <th>Tên vai trò</th>
                                    <th>Mô tả</th>
                                    <th class="text-center">Số nhân sự</th>
                                    <th class="text-center">Số quyền</th>
                                    <th class="text-center" style="width:230px;">Thao tác</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($roles as $r): ?>
                                    <tr>
                                        <td class="text-center fw-semibold text-muted">#<?= (int)$r['id'] ?></td>
                                        <td>
                                            <strong><?= htmlspecialchars($r['name']) ?></strong>
                                            <?php if ((int)$r['id'] === 1): ?>
                                                <span class="badge bg-primary ms-1">Mặc định</span>
                                            <?php endif; ?>
                                        </td>
                                        <td><?= htmlspecialchars($r['description'] ?: 'Chưa có mô tả') ?></td>
                                        <td class="text-center">
                                            <span class="badge bg-light text-dark border"><?= (int)$r['total_users'] ?> tài khoản</span>
                                        </td>
                                        <td class="text-center">
                                            <span class="log-role-tag"><?= (int)$r['total_permissions'] ?> quyền</span>
                                        </td>
                                        <td class="text-center text-nowrap">
                                            <a href="roles.php?tab=permissions&role_id=<?= (int)$r['id'] ?>"
                                               class="btn btn-sm btn-outline-primary me-1"
                                               title="Thiết lập quyền">
                                                <i class="fas fa-sliders"></i>
                                            </a>
                                            <button type="button"
                                                    class="btn btn-sm btn-outline-secondary me-1"
                                                    title="Sửa thông tin"
                                                    onclick='openRoleModal(<?= json_encode($r, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>)'>
                                                <i class="fas fa-pen"></i>
                                            </button>
                                            <?php if ((int)$r['id'] !== 1): ?>
                                                <form method="POST"
                                                      action="roles.php?tab=roles"
                                                      class="d-inline"
                                                      onsubmit="return confirm('Bạn có chắc muốn xóa vai trò <?= htmlspecialchars($r['name'], ENT_QUOTES) ?>?')">
                                                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                                                    <input type="hidden" name="action" value="delete_role">
                                                    <input type="hidden" name="role_id" value="<?= (int)$r['id'] ?>">
                                                    <button type="submit" class="btn btn-sm btn-outline-danger" title="Xóa vai trò">
                                                        <i class="fas fa-trash"></i>
                                                    </button>
                                                </form>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <div class="card shadow-sm">
                <div class="card-header">
                    <h5 class="mb-0 fw-bold" style="font-size:18px;">
                        <i class="fas fa-list-check me-2"></i>
                        Danh mục tất cả quyền trong hệ thống (<?= $totalPerms ?>)
                    </h5>
                </div>
                <div class="card-body">
                    <div class="table-responsive">
                        <table class="table table-bordered table-hover align-middle mb-0">
                            <thead class="table-light">
                                <tr>
                                    <th class="text-center" style="width:70px;">ID</th>
                                    <th>Mã quyền</th>
                                    <th>Mô tả chức năng</th>
                                    <th>Vai trò đang sở hữu</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($permissions as $perm):
                                    $pid = (int)$perm['id'];
                                    $owners = [];
                                    foreach ($roles as $r) {
                                        if (isset($rolePermMap[(int)$r['id']][$pid])) {
                                            $owners[] = $r['name'];
                                        }
                                    }
                                ?>
                                    <tr>
                                        <td class="text-center text-muted">#<?= $pid ?></td>
                                        <td><code><?= htmlspecialchars($perm['name']) ?></code></td>
                                        <td><?= htmlspecialchars($perm['description'] ?: '—') ?></td>
                                        <td>
                                            <?php if (!empty($owners)): ?>
                                                <?php foreach ($owners as $ownerName): ?>
                                                    <span class="log-role-tag me-1 mb-1"><?= htmlspecialchars($ownerName) ?></span>
                                                <?php endforeach; ?>
                                            <?php else: ?>
                                                <span class="text-muted small">Chưa gán cho vai trò nào</span>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>

    </div>
</main>

<!-- MODAL THÊM / SỬA VAI TRÒ -->
<div class="modal fade" id="roleModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form method="POST" action="roles.php?tab=roles" class="modal-content">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
            <input type="hidden" name="action" id="role_form_action" value="create_role">
            <input type="hidden" name="role_id" id="role_form_id" value="">

            <div class="modal-header" style="background:#F0EFF9; color:#5B51A6;">
                <h5 class="modal-title fw-bold" id="role_modal_title">
                    <i class="fas fa-user-shield me-2"></i> Thêm vai trò mới
                </h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Đóng"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3">
                    <label class="form-label fw-semibold">Tên vai trò <span class="text-danger">*</span></label>
                    <input type="text" name="role_name" id="role_form_name" class="form-control" maxlength="50" required placeholder="Ví dụ: Nhân viên tư vấn">
                </div>
                <div class="mb-0">
                    <label class="form-label fw-semibold">Mô tả vai trò</label>
                    <textarea name="role_description" id="role_form_desc" class="form-control" rows="3" maxlength="255" placeholder="Mô tả phạm vi công việc của vai trò này..."></textarea>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-light border" data-bs-dismiss="modal">Đóng</button>
                <button type="submit" class="btn btn-create-account">
                    <i class="fas fa-floppy-disk me-1"></i> Lưu vai trò
                </button>
            </div>
        </form>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script>
function switchRoleTab(tab) {
    document.getElementById('panelPermissions').classList.toggle('active', tab === 'permissions');
    document.getElementById('panelAccounts').classList.toggle('active', tab === 'accounts');
    document.getElementById('panelRoles').classList.toggle('active', tab === 'roles');

    document.getElementById('tabPermissions').classList.toggle('active', tab === 'permissions');
    document.getElementById('tabAccounts').classList.toggle('active', tab === 'accounts');
    document.getElementById('tabRoles').classList.toggle('active', tab === 'roles');
}

function toggleAllPerms(checked) {
    document.querySelectorAll('.perm-checkbox').forEach(function (cb) {
        if (cb.dataset.locked === '1') {
            cb.checked = true;
            return;
        }
        cb.checked = checked;
    });
}

function toggleGroupPerms(groupKey) {
    const box = document.querySelector('[data-perm-group="' + groupKey + '"]');
    if (!box) return;
    const boxes = Array.from(box.querySelectorAll('.perm-checkbox'));
    const selectable = boxes.filter(cb => cb.dataset.locked !== '1');
    if (selectable.length === 0) return;
    const allChecked = selectable.every(cb => cb.checked);
    selectable.forEach(cb => { cb.checked = !allChecked; });
}

function openRoleModal(role = null) {
    if (role) {
        document.getElementById('role_form_action').value = 'update_role';
        document.getElementById('role_form_id').value = role.id;
        document.getElementById('role_form_name').value = role.name || '';
        document.getElementById('role_form_desc').value = role.description || '';
        document.getElementById('role_modal_title').innerHTML = '<i class="fas fa-pen me-2"></i> Cập nhật vai trò';
        new bootstrap.Modal(document.getElementById('roleModal')).show();
    } else {
        document.getElementById('role_form_action').value = 'create_role';
        document.getElementById('role_form_id').value = '';
        document.getElementById('role_form_name').value = '';
        document.getElementById('role_form_desc').value = '';
        document.getElementById('role_modal_title').innerHTML = '<i class="fas fa-user-shield me-2"></i> Thêm vai trò mới';
    }
}
</script>
</body>
</html>
