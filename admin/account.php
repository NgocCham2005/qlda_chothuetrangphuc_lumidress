
<?php
require_once 'admin_check.php';

$adminId = (int)$_SESSION['admin']['id'];

// Chỉ Thu ngân và Nhân viên kiểm đồ được sử dụng trang này
$stmt = $conn->prepare("
    SELECT role_id
    FROM admin_roles
    WHERE admin_id = ?
    LIMIT 1
");
$stmt->bind_param('i', $adminId);
$stmt->execute();
$currentRole = $stmt->get_result()->fetch_assoc();

if (!in_array((int)($currentRole['role_id'] ?? 0), [2, 3], true)) {
    http_response_code(403);
    exit('Bạn không có quyền truy cập.');
}

// CSRF
if (empty($_SESSION['account_csrf'])) {
    $_SESSION['account_csrf'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['account_csrf'];

$success = '';
$error = '';

// Xử lý cập nhật thông tin hoặc đổi mật khẩu
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (
            !isset($_POST['csrf_token']) ||
            !hash_equals($csrfToken, $_POST['csrf_token'])
        ) {
            throw new Exception('Yêu cầu không hợp lệ. Vui lòng tải lại trang.');
        }

        $action = $_POST['action'] ?? '';

        // CẬP NHẬT THÔNG TIN
        if ($action === 'update_profile') {
            $fullname = trim($_POST['fullname'] ?? '');
            $username = trim($_POST['username'] ?? '');

            if ($fullname === '' || $username === '') {
                throw new Exception('Vui lòng nhập đầy đủ thông tin.');
            }

            if (mb_strlen($fullname) > 255 || mb_strlen($username) > 100) {
                throw new Exception('Họ tên hoặc tên đăng nhập quá dài.');
            }

            // Kiểm tra tên đăng nhập trùng
            $check = $conn->prepare("
                SELECT id
                FROM admins
                WHERE username = ? AND id <> ?
                LIMIT 1
            ");
            $check->bind_param('si', $username, $adminId);
            $check->execute();

            if ($check->get_result()->num_rows > 0) {
                throw new Exception('Tên đăng nhập đã được sử dụng.');
            }

            $stmt = $conn->prepare("
                UPDATE admins
                SET fullname = ?, username = ?
                WHERE id = ?
            ");
            $stmt->bind_param('ssi', $fullname, $username, $adminId);
            $stmt->execute();

            $_SESSION['admin']['fullname'] = $fullname;
            $_SESSION['admin']['username'] = $username;

            log_activity($conn, $adminId, 'UPDATE_PROFILE', "Cập nhật thông tin cá nhân ({$fullname} - {$username}).");

            $success = 'Cập nhật thông tin cá nhân thành công.';
        }

        // ĐỔI MẬT KHẨU
        elseif ($action === 'change_password') {
            $currentPassword = $_POST['current_password'] ?? '';
            $newPassword = $_POST['new_password'] ?? '';
            $confirmPassword = $_POST['confirm_password'] ?? '';

            if (
                $currentPassword === '' ||
                $newPassword === '' ||
                $confirmPassword === ''
            ) {
                throw new Exception('Vui lòng nhập đầy đủ thông tin mật khẩu.');
            }

            if (strlen($newPassword) < 8) {
                throw new Exception('Mật khẩu mới phải có ít nhất 8 ký tự.');
            }

            if ($newPassword !== $confirmPassword) {
                throw new Exception('Mật khẩu xác nhận không khớp.');
            }

            // Lấy mật khẩu hiện tại
            $stmt = $conn->prepare("
                SELECT password
                FROM admins
                WHERE id = ?
                LIMIT 1
            ");
            $stmt->bind_param('i', $adminId);
            $stmt->execute();
            $account = $stmt->get_result()->fetch_assoc();

            if (!$account || !password_verify($currentPassword, $account['password'])) {
                throw new Exception('Mật khẩu hiện tại không chính xác.');
            }

            if (password_verify($newPassword, $account['password'])) {
                throw new Exception('Mật khẩu mới phải khác mật khẩu hiện tại.');
            }

            $hashedPassword = password_hash($newPassword, PASSWORD_DEFAULT);

            $stmt = $conn->prepare("
                UPDATE admins
                SET password = ?
                WHERE id = ?
            ");
            $stmt->bind_param('si', $hashedPassword, $adminId);
            $stmt->execute();

            log_activity($conn, $adminId, 'CHANGE_PASSWORD', 'Thay đổi mật khẩu đăng nhập.');

            $success = 'Đổi mật khẩu thành công.';
        } else {
            throw new Exception('Thao tác không hợp lệ.');
        }

    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
}

// Lấy thông tin tài khoản hiện tại
$stmt = $conn->prepare("
    SELECT fullname, username, created_at
    FROM admins
    WHERE id = ?
    LIMIT 1
");
$stmt->bind_param('i', $adminId);
$stmt->execute();
$account = $stmt->get_result()->fetch_assoc();

include 'header.php';
?>

<style>
.account-card {
    border: none;
    border-radius: 12px;
    overflow: hidden;
    box-shadow: 0 2px 12px rgba(0,0,0,.06);
}

.account-card .card-header {
    background: #F0EFF9;
    color: #5B51A6;
    padding: 16px 20px;
    font-weight: 700;
}

.account-card .card-body {
    padding: 24px;
}

.account-icon {
    width: 45px;
    height: 45px;
    border-radius: 12px;
    background: #F0EFF9;
    color: #5B51A6;
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 20px;
}

.btn-account {
    background: #5B51A6;
    border-color: #5B51A6;
    color: white;
}

.btn-account:hover {
    background: #494087;
    border-color: #494087;
    color: white;
}
</style>

<div class="container-fluid">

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

    <div class="row g-4">

        <!-- THÔNG TIN CÁ NHÂN -->
        <div class="col-lg-6">
            <div class="card account-card h-100">
                <div class="card-header">
                    <div class="d-flex align-items-center gap-3">
                        <div class="account-icon">
                            <i class="fas fa-user-edit"></i>
                        </div>
                        <div>
                            <h5 class="mb-1 fw-bold">Thông tin cá nhân</h5>
                            <small class="text-muted">Cập nhật thông tin tài khoản</small>
                        </div>
                    </div>
                </div>

                <div class="card-body">
                    <form method="POST">
                        <input type="hidden" name="csrf_token"
                               value="<?= htmlspecialchars($csrfToken) ?>">
                        <input type="hidden" name="action"
                               value="update_profile">

                        <div class="mb-3">
                            <label class="form-label fw-semibold">Họ và tên</label>
                            <input type="text"
                                   name="fullname"
                                   class="form-control"
                                   maxlength="255"
                                   required
                                   value="<?= htmlspecialchars($account['fullname'] ?? '') ?>">
                        </div>

                        <div class="mb-3">
                            <label class="form-label fw-semibold">Tên đăng nhập</label>
                            <input type="text"
                                   name="username"
                                   class="form-control"
                                   maxlength="100"
                                   required
                                   value="<?= htmlspecialchars($account['username'] ?? '') ?>">
                        </div>

                        <div class="mb-3">
                            <label class="form-label fw-semibold">Vai trò</label>
                            <input type="text"
                                   class="form-control"
                                   value="<?= htmlspecialchars($_SESSION['admin']['role_name'] ?? '') ?>"
                                   disabled>
                            <small class="text-muted">
                                Vai trò do Quản trị viên quản lý.
                            </small>
                        </div>

                        <button type="submit" class="btn btn-account">
                            <i class="fas fa-save me-1"></i>
                            Lưu thay đổi
                        </button>
                    </form>
                </div>
            </div>
        </div>

        <!-- ĐỔI MẬT KHẨU -->
        <div class="col-lg-6">
            <div class="card account-card h-100">
                <div class="card-header">
                    <div class="d-flex align-items-center gap-3">
                        <div class="account-icon">
                            <i class="fas fa-lock"></i>
                        </div>
                        <div>
                            <h5 class="mb-1 fw-bold">Đổi mật khẩu</h5>
                            <small class="text-muted">Bảo mật tài khoản của bạn</small>
                        </div>
                    </div>
                </div>

                <div class="card-body">
                    <form method="POST">
                        <input type="hidden" name="csrf_token"
                               value="<?= htmlspecialchars($csrfToken) ?>">
                        <input type="hidden" name="action"
                               value="change_password">

                        <div class="mb-3">
                            <label class="form-label fw-semibold">
                                Mật khẩu hiện tại
                            </label>
                            <input type="password"
                                   name="current_password"
                                   class="form-control"
                                   required
                                   autocomplete="current-password">
                        </div>

                        <div class="mb-3">
                            <label class="form-label fw-semibold">
                                Mật khẩu mới
                            </label>
                            <input type="password"
                                   name="new_password"
                                   class="form-control"
                                   required
                                   minlength="8"
                                   autocomplete="new-password">
                            <small class="text-muted">
                                Mật khẩu phải có ít nhất 8 ký tự.
                            </small>
                        </div>

                        <div class="mb-4">
                            <label class="form-label fw-semibold">
                                Xác nhận mật khẩu mới
                            </label>
                            <input type="password"
                                   name="confirm_password"
                                   class="form-control"
                                   required
                                   minlength="8"
                                   autocomplete="new-password">
                        </div>

                        <button type="submit" class="btn btn-account">
                            <i class="fas fa-key me-1"></i>
                            Đổi mật khẩu
                        </button>
                    </form>
                </div>
            </div>
        </div>

    </div>
</div>

<?php include 'footer.php'; ?>
