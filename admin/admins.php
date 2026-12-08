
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

include 'header.php';
?>

<div class="container-fluid">

    <?php if ($success): ?>
        <div class="alert alert-success">
            <?= htmlspecialchars($success) ?>
        </div>
    <?php endif; ?>

    <?php if ($error): ?>
        <div class="alert alert-danger">
            <?= htmlspecialchars($error) ?>
        </div>
    <?php endif; ?>

    <!-- FORM TẠO TÀI KHOẢN -->
    <div class="card shadow-sm mb-4">
        <div class="card-header" style="background:#F3EFF8; color:#70518F;">
<h5 class="mb-0 fw-bold" style="color:#70518F; font-size:18px;">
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
                        <label class="form-label">Họ và tên</label>
                        <input type="text" name="fullname"
                               class="form-control" required maxlength="255">
                    </div>

                    <div class="col-md-6">
                        <label class="form-label">Tên đăng nhập</label>
                        <input type="text" name="username"
                               class="form-control" required maxlength="100">
                    </div>

                    <div class="col-md-6">
                        <label class="form-label">Mật khẩu</label>
                        <input type="password" name="password"
                               class="form-control" required minlength="8">
                        <small class="text-muted">Tối thiểu 8 ký tự.</small>
                    </div>

                    <div class="col-md-6">
                        <label class="form-label">Vai trò</label>
                        <select name="role_id" class="form-select" required>
                            <option value="">-- Chọn vai trò --</option>
                            <?php while ($role = $rolesResult->fetch_assoc()): ?>
                                <option value="<?= (int)$role['id'] ?>">
                                    <?= htmlspecialchars($role['name']) ?>
                                </option>
                            <?php endwhile; ?>
                        </select>
                    </div>
                </div>

                <div class="mt-3">
                    <button type="submit" class="btn text-white" style="background:#8064A2; border-color:#8064A2;">
                        <i class="fas fa-user-plus me-1"></i>
                        Tạo tài khoản
                    </button>
                </div>
            </form>
        </div>
    </div>

    <!-- DANH SÁCH TÀI KHOẢN -->
    <div class="card shadow-sm">
    <div class="card-header" style="background:#F3EFF8; color:#70518F;">            
<h5 class="mb-0 fw-bold" style="color:#70518F; font-size:18px;">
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

<?php include 'footer.php'; ?>
