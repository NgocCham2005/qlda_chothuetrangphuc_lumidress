
<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Chỉ xóa phiên đăng nhập quản trị hệ thống
unset($_SESSION['system_admin']);
unset($_SESSION['system_admin_csrf']);
unset($_SESSION['system_admin_login_csrf']);

// Không hủy toàn bộ session để tránh ảnh hưởng khu vực nhân viên
header('Location: login.php');
exit;
