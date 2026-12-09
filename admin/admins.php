
<?php
require_once 'admin_check.php';

// Chỉ Quản trị viên được quản lý tài khoản
$adminId = (int) $_SESSION['admin']['id'];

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
if (empty($_SESSION['admin_csrf'])) {
    $_SESSION['admin_csrf'] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION['admin_csrf'];
$success = '';
$error = '';

// Xử lý tạo tài khoản và khóa/mở khóa
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (
            !isset($_POST['csrf_token']) ||
            !hash_equals($csrfToken, $_POST['csrf_token'])
        ) {
            throw new Exception('Yêu cầu không hợp lệ. Vui lòng tải lại trang.');
        }

        $action = $_POST['action'] ?? '';

        // TẠO TÀI KHOẢN
        if ($action === 'create') {
            $fullname = trim($_POST['fullname'] ?? '');
            $username = trim($_POST['username'] ?? '');
            $password = $_POST['password'] ?? '';
            $roleId = (int)($_POST['role_id'] ?? 0);

            if ($fullname === '' || $username === '' || $password === '') {
                throw new Exception('Vui lòng nhập đầy đủ thông tin.');
            }

            if (mb_strlen($fullname) > 255 || mb_strlen($username) > 100) {
                throw new Exception('Họ tên hoặc tên đăng nhập quá dài.');
            }

            if (strlen($password) < 8) {
                throw new Exception('Mật khẩu phải có ít nhất 8 ký tự.');
            }

            if (!in_array($roleId, [1, 2, 3], true)) {
                throw new Exception('Vai trò không hợp lệ.');
            }

            // Kiểm tra tên đăng nhập đã tồn tại
            $check = $conn->prepare("
                SELECT id FROM admins WHERE username = ? LIMIT 1
            ");
            $check->bind_param('s', $username);
            $check->execute();

            if ($check->get_result()->num_rows > 0) {
                throw new Exception('Tên đăng nhập đã tồn tại.');
            }

            $hashedPassword = password_hash($password, PASSWORD_DEFAULT);

            $conn->begin_transaction();

            try {
                $stmt = $conn->prepare("
                    INSERT INTO admins (fullname, username, password, status)
                    VALUES (?, ?, ?, 1)
                ");
                $stmt->bind_param('sss', $fullname, $username, $hashedPassword);
                $stmt->execute();

                $newAdminId = $conn->insert_id;

                $stmt = $conn->prepare("
                    INSERT INTO admin_roles (admin_id, role_id)
                    VALUES (?, ?)
                ");
                $stmt->bind_param('ii', $newAdminId, $roleId);
                $stmt->execute();

                $conn->commit();
                $success = 'Tạo tài khoản thành công.';
            } catch (Throwable $e) {
                $conn->rollback();
                throw $e;
            }
        }

        // KHÓA / MỞ KHÓA TÀI KHOẢN
        elseif ($action === 'toggle_status') {
            $targetId = (int)($_POST['admin_id'] ?? 0);
            $newStatus = (int)($_POST['status'] ?? -1);

            if ($targetId <= 0 || !in_array($newStatus, [0, 1], true)) {
                throw new Exception('Thông tin tài khoản không hợp lệ.');
            }

            if ($targetId === $adminId && $newStatus === 0) {
                throw new Exception('Bạn không thể tự khóa tài khoản đang sử dụng.');
            }

            // Kiểm tra tài khoản tồn tại
            $check = $conn->prepare("
                SELECT id, status
                FROM admins
                WHERE id = ?
                LIMIT 1
            ");
            $check->bind_param('i', $targetId);
            $check->execute();
            $target = $check->get_result()->fetch_assoc();

            if (!$target) {
                throw new Exception('Không tìm thấy tài khoản.');
            }

            if ((int)$target['status'] === $newStatus) {
                throw new Exception('Tài khoản đã ở trạng thái này.');
            }

            // Không cho khóa Quản trị viên cuối cùng còn hoạt động
            if ($newStatus === 0) {
                $checkAdmin = $conn->prepare("
                    SELECT COUNT(*) AS total
                    FROM admins a
                    JOIN admin_roles ar ON ar.admin_id = a.id
                    WHERE ar.role_id = 1
                      AND a.status = 1
                      AND a.id <> ?
                ");
                $checkAdmin->bind_param('i', $targetId);
                $checkAdmin->execute();
                $activeAdmins = (int)$checkAdmin->get_result()->fetch_assoc()['total'];

                $targetRole = $conn->prepare("
                    SELECT role_id
                    FROM admin_roles
                    WHERE admin_id = ?
                    LIMIT 1
                ");
                $targetRole->bind_param('i', $targetId);
                $targetRole->execute();
                $targetRoleId = (int)($targetRole->get_result()->fetch_assoc()['role_id'] ?? 0);

                if ($targetRoleId === 1 && $activeAdmins === 0) {
                    throw new Exception('Không thể khóa Quản trị viên cuối cùng đang hoạt động.');
                }
            }

            $stmt = $conn->prepare("
                UPDATE admins
                SET status = ?
                WHERE id = ?
            ");
            $stmt->bind_param('ii', $newStatus, $targetId);
            $stmt->execute();

            $success = $newStatus === 1
                ? 'Mở khóa tài khoản thành công.'
                : 'Khóa tài khoản thành công.';
        } else {
            throw new Exception('Thao tác không hợp lệ.');
        }
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
}

// Lấy danh sách vai trò
$rolesResult = $conn->query("
    SELECT id, name
    FROM roles
    ORDER BY id
");

// Lấy danh sách tài khoản
$accounts = $conn->query("
    SELECT
        a.id,
        a.fullname,
        a.username,
        a.status,
        a.created_at,
        r.id AS role_id,
        r.name AS role_name
    FROM admins a
    LEFT JOIN admin_roles ar ON ar.admin_id = a.id
    LEFT JOIN roles r ON r.id = ar.role_id
    ORDER BY a.id DESC
");

?>

<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Quản lý tài khoản - Lumi Dress</title>

    <link rel="icon" href="../assets/images/favicon.svg" type="image/svg+xml">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">

    <style>

body {
    background: #F7F5FA;
    font-family: Arial, sans-serif;
}

.system-navbar {
    background: #5B51A6;
    color: white;
    padding: 16px 28px;
    display: flex;
    align-items: center;
    justify-content: space-between;
    box-shadow: 0 2px 8px rgba(0,0,0,.12);
}

.system-navbar h4 {
    margin: 0;
    font-weight: 700;
}

.system-navbar a {
    color: white;
    text-decoration: none;
}

.system-content {
    padding: 30px;
    max-width: 1400px;
    margin: auto;
}

.system-heading {
    color: #5B51A6;
    font-weight: 700;
    margin-bottom: 5px;
}

.system-subtitle {
    color: #777;
    margin-bottom: 25px;
}

/* Tabs */
.account-tabs {
    display: flex;
    gap: 8px;
    border-bottom: 2px solid #DCD9F0;
    margin-bottom: 22px;
}

.account-tab {
    border: 1px solid #5B51A6;
    background: white;
    color: #5B51A6;
    padding: 13px 22px;
    font-weight: 600;
    border-radius: 8px 8px 0 0;
    transition: .2s;
}

.account-tab:hover {
    background: #F0EFF9;
    color: #494087;
}

.account-tab.active {
    background: #5B51A6;
    border-color: #5B51A6;
    color: white;
}

/* Nội dung */
.tab-content-panel {
    display: none;
}

.tab-content-panel.active {
    display: block;
}

.card {
    border: 0;
    border-radius: 12px;
    overflow: hidden;
}

.card-header {
    padding: 16px 20px;
    background: #F0EFF9 !important;
    color: #5B51A6 !important;
}

.card-header h5 {
    color: #5B51A6 !important;
}

.card-body {
    padding: 22px;
}

/* Nút tạo tài khoản */
.btn-create-account {
    background: #5B51A6;
    border: 1px solid #5B51A6;
    color: white;
}

.btn-create-account:hover {
    background: #494087;
    border-color: #494087;
    color: white;
}

.table th {
    white-space: nowrap;
}

@media (max-width: 768px) {
    .system-navbar {
        padding: 14px 16px;
    }

    .system-content {
        padding: 20px 12px;
    }

    .account-tabs {
        gap: 5px;
    }

    .account-tab {
        flex: 1;
        padding: 12px 8px;
        font-size: 13px;
    }
}

    </style>
</head>

<body>

<nav class="system-navbar">
<div>
    <img src="../assets/images/logo-white.svg"
         alt="Lumi Dress"
         style="height:60px; width:auto;">
</div>

    <div class="d-flex align-items-center gap-3">
        <span>
            <i class="fas fa-user-circle me-1"></i>
            <?= htmlspecialchars($_SESSION['admin']['fullname']) ?>
        </span>

        <a href="../logout.php" title="Đăng xuất">
            <i class="fas fa-right-from-bracket"></i>
            Đăng xuất
        </a>
    </div>
</nav>

<main class="system-content">

    <h3 class="system-heading">Quản trị hệ thống</h3>
    <p class="system-subtitle">
        Quản lý tài khoản và quyền truy cập hệ thống Lumi Dress.
    </p>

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

    <!-- TABS -->
    <div class="account-tabs">
        <button type="button"
                class="account-tab"
                id="tabCreate"
                onclick="switchTab('create')">
            <i class="fas fa-user-plus me-2"></i>
            Tạo tài khoản
        </button>

        <button type="button"
                class="account-tab active"
                id="tabList"
                onclick="switchTab('list')">
            <i class="fas fa-users me-2"></i>
            Danh sách tài khoản
        </button>
    </div>

    <!-- TAB TẠO TÀI KHOẢN -->
    <div id="panelCreate" class="tab-content-panel">

        <div class="card shadow-sm">
            <div class="card-header" style="background:#F3EFF8; color:#70518F;">
                <h5 class="mb-0 fw-bold" style="font-size:18px;">
                    <i class="fas fa-user-plus me-2"></i>
                    Tạo tài khoản nhân viên
                </h5>
            </div>

            <div class="card-body">
                <form method="POST">
                    <input type="hidden" name="csrf_token"
                           value="<?= htmlspecialchars($csrfToken) ?>">
                    <input type="hidden" name="action" value="create">

                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label fw-semibold">Họ và tên</label>
                            <input type="text" name="fullname"
                                   class="form-control" required maxlength="255">
                        </div>

                        <div class="col-md-6">
                            <label class="form-label fw-semibold">Tên đăng nhập</label>
                            <input type="text" name="username"
                                   class="form-control" required maxlength="100">
                        </div>

                        <div class="col-md-6">
                            <label class="form-label fw-semibold">Mật khẩu</label>
                            <input type="password" name="password"
                                   class="form-control" required minlength="8">
                            <small class="text-muted">Tối thiểu 8 ký tự.</small>
                        </div>

                        <div class="col-md-6">
                            <label class="form-label fw-semibold">Vai trò</label>
                            <select name="role_id" class="form-select" required>
                                <option value="">-- Chọn vai trò --</option>
                                <?php
                                $rolesResult->data_seek(0);
                                while ($role = $rolesResult->fetch_assoc()):
                                ?>
                                    <option value="<?= (int)$role['id'] ?>">
                                        <?= htmlspecialchars($role['name']) ?>
                                    </option>
                                <?php endwhile; ?>
                            </select>
                        </div>
                    </div>

                    <div class="mt-4">
                        <button type="submit" class="btn text-white"
                                style="background:#8064A2; border-color:#8064A2;">
                            <i class="fas fa-user-plus me-1"></i>
                            Tạo tài khoản
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- TAB DANH SÁCH TÀI KHOẢN -->
    <div id="panelList" class="tab-content-panel active">

        <div class="card shadow-sm">
            <div class="card-header" style="background:#F3EFF8; color:#70518F;">
                <h5 class="mb-0 fw-bold" style="font-size:18px;">
                    <i class="fas fa-users me-2"></i>
                    Danh sách tài khoản
                </h5>
            </div>

            <div class="card-body">
                <div class="table-responsive">
                    <table class="table table-bordered table-hover align-middle">
                        <thead class="table-light">
                            <tr>
                                <th class="text-center">ID</th>
                                <th>Họ và tên</th>
                                <th>Tên đăng nhập</th>
                                <th>Vai trò</th>
                                <th class="text-center">Trạng thái</th>
                                <th class="text-center">Ngày tạo</th>
                                <th class="text-center">Thao tác</th>
                            </tr>
                        </thead>

                        <tbody>
                            <?php if ($accounts->num_rows > 0): ?>
                                <?php while ($account = $accounts->fetch_assoc()): ?>
                                    <tr>
                                        <td class="text-center">
                                            <?= (int)$account['id'] ?>
                                        </td>

                                        <td>
                                            <?= htmlspecialchars($account['fullname']) ?>
                                        </td>

                                        <td>
                                            <?= htmlspecialchars($account['username']) ?>
                                        </td>

                                        <td>
                                            <?= htmlspecialchars($account['role_name'] ?? 'Chưa phân quyền') ?>
                                        </td>

                                        <td class="text-center">
                                            <?php if ((int)$account['status'] === 1): ?>
                                                <span class="badge bg-success">Đang hoạt động</span>
                                            <?php else: ?>
                                                <span class="badge bg-danger">Đã khóa</span>
                                            <?php endif; ?>
                                        </td>

                                        <td class="text-center">
                                            <?= $account['created_at']
                                                ? date('d/m/Y H:i', strtotime($account['created_at']))
                                                : '—' ?>
                                        </td>

                                        <td class="text-center">
                                            <?php if ((int)$account['id'] !== $adminId): ?>
                                                <form method="POST"
                                                      class="d-inline"
                                                      onsubmit="return confirm('Bạn có chắc chắn muốn <?= (int)$account['status'] === 1 ? 'khóa' : 'mở khóa' ?> tài khoản này?')">

                                                    <input type="hidden" name="csrf_token"
                                                           value="<?= htmlspecialchars($csrfToken) ?>">
                                                    <input type="hidden" name="action"
                                                           value="toggle_status">
                                                    <input type="hidden" name="admin_id"
                                                           value="<?= (int)$account['id'] ?>">
                                                    <input type="hidden" name="status"
                                                           value="<?= (int)$account['status'] === 1 ? 0 : 1 ?>">

                                                    <?php if ((int)$account['status'] === 1): ?>
                                                        <button type="submit"
                                                                class="btn btn-sm btn-outline-danger">
                                                            <i class="fas fa-lock me-1"></i>
                                                            Khóa
                                                        </button>
                                                    <?php else: ?>
                                                        <button type="submit"
                                                                class="btn btn-sm btn-outline-success">
                                                            <i class="fas fa-lock-open me-1"></i>
                                                            Mở khóa
                                                        </button>
                                                    <?php endif; ?>
                                                </form>
                                            <?php else: ?>
                                                <span class="text-muted">Tài khoản hiện tại</span>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endwhile; ?>
                            <?php else: ?>
                                <tr>
                                    <td colspan="7" class="text-center text-muted">
                                        Chưa có tài khoản nào.
                                    </td>
                                </tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

</main>

<script>
function switchTab(tab) {
    document.getElementById('panelCreate').classList.toggle('active', tab === 'create');
    document.getElementById('panelList').classList.toggle('active', tab === 'list');

    document.getElementById('tabCreate').classList.toggle('active', tab === 'create');
    document.getElementById('tabList').classList.toggle('active', tab === 'list');
}

// Sau khi tạo tài khoản thành công, chuyển sang tab danh sách
<?php if ($success): ?>
switchTab('list');
<?php endif; ?>
</script>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

</body>
</html>
