
<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once '../config.php';

// Kiểm tra đăng nhập
if (!isset($_SESSION['admin']['id'])) {
    http_response_code(403);
    exit('Vui lòng đăng nhập.');
}

$adminId = (int) $_SESSION['admin']['id'];

// Kiểm tra tài khoản còn hoạt động
$stmt = $conn->prepare("
    SELECT status
    FROM admins
    WHERE id = ?
    LIMIT 1
");

$stmt->bind_param('i', $adminId);
$stmt->execute();
$admin = $stmt->get_result()->fetch_assoc();

if (!$admin || (int)$admin['status'] !== 1) {
    $_SESSION = [];
    session_destroy();

    http_response_code(403);
    exit('Tài khoản đã bị khóa hoặc không còn tồn tại.');
}

// Lấy danh sách quyền của tài khoản
$stmt = $conn->prepare("
    SELECT DISTINCT p.name AS permission
    FROM admin_roles ar
    JOIN roles_permissions rp ON rp.role_id = ar.role_id
    JOIN permissions p ON p.id = rp.permission_id
    WHERE ar.admin_id = ?
");

$stmt->bind_param('i', $adminId);
$stmt->execute();

$result = $stmt->get_result();

$_SESSION['admin']['permissions'] = [];

while ($row = $result->fetch_assoc()) {
    $_SESSION['admin']['permissions'][] = $row['permission'];
}

// Hàm kiểm tra quyền
if (!function_exists('has_permission')) {
    function has_permission($permission) {
        return in_array(
            $permission,
            $_SESSION['admin']['permissions'] ?? [],
            true
        );
    }
}

// Hàm chặn truy cập khi không đủ quyền
if (!function_exists('require_permission')) {
    function require_permission($permission) {
        if (!has_permission($permission)) {
            http_response_code(403);
            exit('Bạn không có quyền thực hiện chức năng này.');
        }
    }
}
