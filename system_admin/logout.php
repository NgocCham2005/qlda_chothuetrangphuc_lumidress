
<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once '../config.php';
if (!empty($_SESSION['system_admin']['id'])) {
    log_activity($conn, (int)$_SESSION['system_admin']['id'], 'SYSTEM_LOGOUT', 'Đăng xuất khỏi khu vực quản trị hệ thống (' . ($_SESSION['system_admin']['username'] ?? '') . ').');
}

// Chỉ xóa phiên đăng nhập quản trị hệ thống
unset($_SESSION['system_admin']);
unset($_SESSION['system_admin_csrf']);
unset($_SESSION['system_admin_login_csrf']);
unset($_SESSION['system_admin_logs_csrf']);

// Không hủy toàn bộ session để tránh ảnh hưởng khu vực nhân viên
header('Location: login.php');
exit;
