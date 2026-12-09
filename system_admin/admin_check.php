
<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once '../config.php';

// Kiểm tra đăng nhập quản trị hệ thống
if (!isset($_SESSION['system_admin']['id'])) {
    header('Location: login.php');
    exit;
}

$adminId = (int)$_SESSION['system_admin']['id'];

// Kiểm tra tài khoản còn hoạt động và có đúng role Quản trị viên
$stmt = $conn->prepare("
    SELECT a.id, a.fullname, a.username, a.status, ar.role_id
    FROM admins a
    JOIN admin_roles ar ON ar.admin_id = a.id
    WHERE a.id = ?
    LIMIT 1
");

$stmt->bind_param('i', $adminId);
$stmt->execute();
$systemAdmin = $stmt->get_result()->fetch_assoc();

if (
    !$systemAdmin ||
    (int)$systemAdmin['status'] !== 1 ||
    (int)$systemAdmin['role_id'] !== 1
) {
    unset($_SESSION['system_admin']);

    header('Location: login.php');
    exit;
}

// Cập nhật thông tin phiên đăng nhập
$_SESSION['system_admin']['fullname'] = $systemAdmin['fullname'];
$_SESSION['system_admin']['username'] = $systemAdmin['username'];
$_SESSION['system_admin']['role_id'] = (int)$systemAdmin['role_id'];
