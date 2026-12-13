
<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once '../config.php';

// Nếu đã đăng nhập khu vực quản trị hệ thống
if (isset($_SESSION['system_admin']['id'])) {
    $adminId = (int)$_SESSION['system_admin']['id'];

    $stmt = $conn->prepare("
        SELECT a.id, a.fullname, a.username, a.status, ar.role_id
        FROM admins a
        JOIN admin_roles ar ON ar.admin_id = a.id
        WHERE a.id = ?
        LIMIT 1
    ");
    $stmt->bind_param('i', $adminId);
    $stmt->execute();
    $admin = $stmt->get_result()->fetch_assoc();

    if (
        $admin &&
        (int)$admin['status'] === 1 &&
        (int)$admin['role_id'] === 1
    ) {
        header('Location: admins.php');
        exit;
    }

    unset($_SESSION['system_admin']);
}

$error = '';

if (empty($_SESSION['system_admin_login_csrf'])) {
    $_SESSION['system_admin_login_csrf'] = bin2hex(random_bytes(32));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrf = $_POST['csrf_token'] ?? '';

    if (
        !is_string($csrf) ||
        !hash_equals($_SESSION['system_admin_login_csrf'], $csrf)
    ) {
        $error = 'Yêu cầu không hợp lệ. Vui lòng tải lại trang.';
    } else {
        $username = trim($_POST['username'] ?? '');
        $password = $_POST['password'] ?? '';

        $stmt = $conn->prepare("
            SELECT
                a.id,
                a.fullname,
                a.username,
                a.password,
                a.status,
                ar.role_id
            FROM admins a
            JOIN admin_roles ar ON ar.admin_id = a.id
            WHERE a.username = ?
            LIMIT 1
        ");

        $stmt->bind_param('s', $username);
        $stmt->execute();
        $admin = $stmt->get_result()->fetch_assoc();

        if (!$admin || !password_verify($password, $admin['password'])) {
            $error = 'Tên đăng nhập hoặc mật khẩu không đúng.';
        } elseif ((int)$admin['status'] !== 1) {
            $error = 'Tài khoản đã bị khóa. Vui lòng liên hệ quản trị viên.';
        } elseif ((int)$admin['role_id'] !== 1) {
            $error = 'Tài khoản không có quyền truy cập khu vực này.';
        } else {
            session_regenerate_id(true);

            $_SESSION['system_admin'] = [
                'id' => (int)$admin['id'],
                'fullname' => $admin['fullname'],
                'username' => $admin['username'],
                'role_id' => 1
            ];

            log_activity($conn, (int)$admin['id'], 'SYSTEM_LOGIN', 'Đăng nhập khu vực quản trị hệ thống (' . $admin['username'] . ').');

            unset($_SESSION['system_admin_login_csrf']);

            header('Location: admins.php');
            exit;
        }
    }
}
?>


<!DOCTYPE html>
<html lang="vi">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Đăng nhập quản trị hệ thống - Lumi Dress</title>

<link rel="icon" href="../assets/images/favicon.svg" type="image/svg+xml">
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">
<link rel="stylesheet" href="../assets/css/admin.css">

<style>
.login-visual {
    background: linear-gradient(145deg, #5B51A6, #39316F);
}

.login-visual h1 {
    font-size: 30px;
}

.login-visual p {
    line-height: 1.7;
}

.login-card-head > span {
    display: inline-block;
    color: #5B51A6;
    background: #F0EFF9;
    padding: 7px 14px;
    border-radius: 20px;
    font-size: 12px;
    font-weight: 700;
    letter-spacing: .5px;
    margin-bottom: 15px;
}

.login-card-head h2 {
    color: #37304F;
}

.login-card .input-icon {
    margin-bottom: 20px;
}

.login-card .form-control:focus {
    border-color: #8176C7;
    box-shadow: 0 0 0 3px rgba(91,81,166,.12);
}

.login-btn {
    background: #5B51A6;
    transition: .2s;
}

.login-btn:hover {
    background: #494087;
}

.system-login-note {
    text-align: center;
    margin-top: 22px;
    color: #888;
    font-size: 12px;
}

.system-login-note i {
    color: #5B51A6;
    margin-right: 5px;
}
</style>
</head>

<body class="login-page">

<div class="login-shell">

    <!-- KHU VỰC GIỚI THIỆU -->
    <div class="login-visual">

        <img src="../assets/images/logo-white.svg" alt="Lumi Dress">

        <h1>Quản trị hệ thống</h1>

        <p>
            Quản lý tài khoản và kiểm soát quyền truy cập
            trên hệ thống Lumi Dress một cách tập trung và an toàn.
        </p>

        <div class="login-points">
            <span>
                <i class="fas fa-users-cog"></i>
                Quản lý tài khoản nhân viên
            </span>

            <span>
                <i class="fas fa-user-shield"></i>
                Kiểm soát quyền truy cập
            </span>

            <span>
                <i class="fas fa-lock"></i>
                Bảo mật hệ thống
            </span>
        </div>

    </div>

    <!-- KHUNG ĐĂNG NHẬP -->
    <form method="post" class="login-card">

        <div class="login-card-head">
            <span>QUẢN TRỊ VIÊN</span>

            <h2>Đăng nhập hệ thống</h2>

            <p>Nhập thông tin tài khoản quản trị để tiếp tục.</p>
        </div>

        <?php if ($error): ?>
            <div class="alert alert-danger">
                <i class="fas fa-exclamation-circle me-2"></i>
                <?= htmlspecialchars($error) ?>
            </div>
        <?php endif; ?>

        <input type="hidden" name="csrf_token"
               value="<?= htmlspecialchars($_SESSION['system_admin_login_csrf']) ?>">

        <label>Tên đăng nhập</label>

        <div class="input-icon">
            <i class="fas fa-user"></i>
            <input type="text"
                   name="username"
                   class="form-control"
                   placeholder="Nhập tên đăng nhập"
                   required
                   autofocus>
        </div>

        <label>Mật khẩu</label>

        <div class="input-icon">
            <i class="fas fa-lock"></i>
            <input type="password"
                   name="password"
                   class="form-control"
                   placeholder="Nhập mật khẩu"
                   required>
        </div>

        <button type="submit" class="login-btn">
            Đăng nhập
            <i class="fas fa-arrow-right"></i>
        </button>

        <div class="system-login-note">
            <i class="fas fa-shield-halved"></i>
            Khu vực dành riêng cho quản trị viên hệ thống
        </div>

    </form>

</div>

</body>
</html>

