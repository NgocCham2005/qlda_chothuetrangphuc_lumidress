<?php
require_once 'admin_check.php';

$adminId = (int)$_SESSION['system_admin']['id'];

// Kiểm tra quyền Quản trị viên và quyền xem nhật ký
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
if (empty($_SESSION['system_admin_logs_csrf'])) {
    $_SESSION['system_admin_logs_csrf'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['system_admin_logs_csrf'];

$success = '';
$error = '';

/**
 * Chuẩn hóa nhãn tiếng Việt, màu sắc và icon cho mã hành động
 */
function get_log_action_meta(string $action): array {
    $map = [
        // Đăng nhập / đăng xuất / tài khoản cá nhân
        'LOGIN'                 => ['label' => 'Đăng nhập vận hành',   'badge' => 'log-badge-auth',    'icon' => 'fa-right-to-bracket',    'group' => 'auth'],
        'LOGOUT'                => ['label' => 'Đăng xuất vận hành',   'badge' => 'log-badge-auth',    'icon' => 'fa-right-from-bracket',  'group' => 'auth'],
        'SYSTEM_LOGIN'          => ['label' => 'Đăng nhập hệ thống',   'badge' => 'log-badge-system',  'icon' => 'fa-shield-halved',       'group' => 'auth'],
        'SYSTEM_LOGOUT'         => ['label' => 'Đăng xuất hệ thống',   'badge' => 'log-badge-system',  'icon' => 'fa-right-from-bracket',  'group' => 'auth'],
        'UPDATE_PROFILE'        => ['label' => 'Cập nhật hồ sơ',       'badge' => 'log-badge-update',  'icon' => 'fa-user-pen',            'group' => 'auth'],
        'CHANGE_PASSWORD'       => ['label' => 'Đổi mật khẩu',         'badge' => 'log-badge-system',  'icon' => 'fa-key',                 'group' => 'auth'],

        // Quản trị tài khoản & nhật ký hệ thống
        'CREATE_ADMIN'          => ['label' => 'Tạo tài khoản NV',     'badge' => 'log-badge-create',  'icon' => 'fa-user-plus',           'group' => 'system'],
        'LOCK_ADMIN'            => ['label' => 'Khóa tài khoản NV',    'badge' => 'log-badge-delete',  'icon' => 'fa-lock',                'group' => 'system'],
        'UNLOCK_ADMIN'          => ['label' => 'Mở khóa tài khoản',    'badge' => 'log-badge-create',  'icon' => 'fa-lock-open',           'group' => 'system'],
        'UPDATE_SHOP_BANK'      => ['label' => 'Cập nhật ngân hàng',   'badge' => 'log-badge-system',  'icon' => 'fa-university',          'group' => 'system'],
        'CLEANUP_LOGS'          => ['label' => 'Dọn dẹp nhật ký',      'badge' => 'log-badge-delete',  'icon' => 'fa-broom',               'group' => 'system'],
        'DELETE_LOG'            => ['label' => 'Xóa dòng nhật ký',     'badge' => 'log-badge-delete',  'icon' => 'fa-trash',               'group' => 'system'],
        'EXPORT_LOGS'           => ['label' => 'Xuất file nhật ký',    'badge' => 'log-badge-system',  'icon' => 'fa-file-csv',            'group' => 'system'],
        'SAVE_ROLE_PERMISSIONS' => ['label' => 'Cập nhật phân quyền',  'badge' => 'log-badge-system',  'icon' => 'fa-user-shield',         'group' => 'system'],
        'ASSIGN_ROLE'           => ['label' => 'Gán vai trò nhân viên','badge' => 'log-badge-update',  'icon' => 'fa-user-tag',            'group' => 'system'],
        'CREATE_ROLE'           => ['label' => 'Tạo vai trò mới',      'badge' => 'log-badge-create',  'icon' => 'fa-plus-circle',         'group' => 'system'],
        'UPDATE_ROLE'           => ['label' => 'Cập nhật vai trò',     'badge' => 'log-badge-update',  'icon' => 'fa-pen',                 'group' => 'system'],
        'DELETE_ROLE'           => ['label' => 'Xóa vai trò',          'badge' => 'log-badge-delete',  'icon' => 'fa-trash',               'group' => 'system'],

        // Phiếu thuê
        'CREATE_RENTAL'         => ['label' => 'Tạo phiếu thuê',       'badge' => 'log-badge-create',  'icon' => 'fa-file-circle-plus',    'group' => 'rental'],
        'UPDATE_RENTAL'         => ['label' => 'Cập nhật phiếu thuê',  'badge' => 'log-badge-update',  'icon' => 'fa-pen-to-square',       'group' => 'rental'],
        'DEPOSIT_RENTAL'        => ['label' => 'Xác nhận thu cọc',     'badge' => 'log-badge-payment', 'icon' => 'fa-coins',               'group' => 'rental'],
        'BAN_GIAO_DO'           => ['label' => 'Bàn giao trang phục',  'badge' => 'log-badge-update',  'icon' => 'fa-box-open',            'group' => 'rental'],
        'RETURN_RENTAL'         => ['label' => 'Khách trả trang phục', 'badge' => 'log-badge-update',  'icon' => 'fa-rotate-left',         'group' => 'rental'],
        'SETTLE_RENTAL'         => ['label' => 'Quyết toán phiếu',     'badge' => 'log-badge-payment', 'icon' => 'fa-file-invoice-dollar', 'group' => 'rental'],
        'CANCEL_RENTAL'         => ['label' => 'Hủy phiếu thuê',       'badge' => 'log-badge-delete',  'icon' => 'fa-ban',                 'group' => 'rental'],
        'APPROVE_CANCEL_RENTAL' => ['label' => 'Duyệt hủy phiếu',      'badge' => 'log-badge-delete',  'icon' => 'fa-check-double',        'group' => 'rental'],
        'REJECT_CANCEL_RENTAL'  => ['label' => 'Từ chối hủy phiếu',    'badge' => 'log-badge-update',  'icon' => 'fa-xmark',               'group' => 'rental'],
        'DELETE_RENTAL'         => ['label' => 'Xóa phiếu thuê',       'badge' => 'log-badge-delete',  'icon' => 'fa-trash',               'group' => 'rental'],

        // Thanh toán
        'PAYMENT'               => ['label' => 'Ghi nhận thanh toán',  'badge' => 'log-badge-payment', 'icon' => 'fa-wallet',              'group' => 'payment'],
        'DELETE_PAYMENT'        => ['label' => 'Xóa giao dịch',        'badge' => 'log-badge-delete',  'icon' => 'fa-trash',               'group' => 'payment'],

        // Trang phục & Danh mục
        'CREATE'                => ['label' => 'Thêm mới dữ liệu',     'badge' => 'log-badge-create',  'icon' => 'fa-plus',                'group' => 'costume'],
        'CREATE_CATEGORY'       => ['label' => 'Thêm danh mục',        'badge' => 'log-badge-create',  'icon' => 'fa-folder-plus',         'group' => 'costume'],
        'UPDATE_CATEGORY'       => ['label' => 'Cập nhật danh mục',    'badge' => 'log-badge-update',  'icon' => 'fa-pen',                 'group' => 'costume'],
        'DELETE_CATEGORY'       => ['label' => 'Xóa danh mục',         'badge' => 'log-badge-delete',  'icon' => 'fa-trash',               'group' => 'costume'],
        'CREATE_COSTUME'        => ['label' => 'Thêm trang phục',      'badge' => 'log-badge-create',  'icon' => 'fa-shirt',               'group' => 'costume'],
        'UPDATE_COSTUME'        => ['label' => 'Cập nhật trang phục',  'badge' => 'log-badge-update',  'icon' => 'fa-shirt',               'group' => 'costume'],
        'INSPECT_COSTUME'       => ['label' => 'Kiểm tra trang phục',  'badge' => 'log-badge-update',  'icon' => 'fa-clipboard-check',     'group' => 'costume'],
        'DELETE_COSTUME'        => ['label' => 'Xóa trang phục',       'badge' => 'log-badge-delete',  'icon' => 'fa-trash',               'group' => 'costume'],

        // Khách hàng
        'CREATE_CUSTOMER'       => ['label' => 'Thêm khách hàng',      'badge' => 'log-badge-create',  'icon' => 'fa-user-plus',           'group' => 'customer'],
        'UPDATE_CUSTOMER'       => ['label' => 'Cập nhật khách hàng',  'badge' => 'log-badge-update',  'icon' => 'fa-user-pen',            'group' => 'customer'],
        'DELETE_CUSTOMER'       => ['label' => 'Xóa khách hàng',       'badge' => 'log-badge-delete',  'icon' => 'fa-user-minus',          'group' => 'customer'],
    ];

    if (isset($map[$action])) {
        return $map[$action];
    }

    return [
        'label' => $action !== '' ? $action : 'Khác',
        'badge' => 'log-badge-system',
        'icon'  => 'fa-bolt',
        'group' => 'system',
    ];
}

function get_group_actions(string $group): array {
    $groups = [
        'auth'     => ['LOGIN', 'LOGOUT', 'SYSTEM_LOGIN', 'SYSTEM_LOGOUT', 'UPDATE_PROFILE', 'CHANGE_PASSWORD'],
        'rental'   => ['CREATE_RENTAL', 'UPDATE_RENTAL', 'DEPOSIT_RENTAL', 'BAN_GIAO_DO', 'RETURN_RENTAL', 'SETTLE_RENTAL', 'CANCEL_RENTAL', 'APPROVE_CANCEL_RENTAL', 'REJECT_CANCEL_RENTAL', 'DELETE_RENTAL'],
        'payment'  => ['PAYMENT', 'DELETE_PAYMENT'],
        'costume'  => ['CREATE', 'CREATE_CATEGORY', 'UPDATE_CATEGORY', 'DELETE_CATEGORY', 'CREATE_COSTUME', 'UPDATE_COSTUME', 'INSPECT_COSTUME', 'DELETE_COSTUME'],
        'customer' => ['CREATE_CUSTOMER', 'UPDATE_CUSTOMER', 'DELETE_CUSTOMER'],
        'system'   => ['CREATE_ADMIN', 'LOCK_ADMIN', 'UNLOCK_ADMIN', 'UPDATE_SHOP_BANK', 'CLEANUP_LOGS', 'DELETE_LOG', 'EXPORT_LOGS', 'SAVE_ROLE_PERMISSIONS', 'ASSIGN_ROLE', 'CREATE_ROLE', 'UPDATE_ROLE', 'DELETE_ROLE'],
    ];
    return $groups[$group] ?? [];
}

function format_relative_time(string $datetime): string {
    $ts = strtotime($datetime);
    if ($ts === false) {
        return '';
    }
    $diff = time() - $ts;
    if ($diff < 0) {
        return '';
    }
    if ($diff < 60) {
        return 'Vừa xong';
    }
    if ($diff < 3600) {
        return floor($diff / 60) . ' phút trước';
    }
    if ($diff < 86400) {
        return floor($diff / 3600) . ' giờ trước';
    }
    if ($diff < 86400 * 7) {
        return floor($diff / 86400) . ' ngày trước';
    }
    return '';
}

// Xử lý POST: xóa đơn lẻ hoặc dọn dẹp nhật ký cũ
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (
            !isset($_POST['csrf_token']) ||
            !hash_equals($csrfToken, $_POST['csrf_token'])
        ) {
            throw new Exception('Yêu cầu không hợp lệ. Vui lòng tải lại trang.');
        }

        $postAction = $_POST['post_action'] ?? '';

        if ($postAction === 'delete_single') {
            $logId = (int)($_POST['log_id'] ?? 0);
            if ($logId <= 0) {
                throw new Exception('Mã nhật ký không hợp lệ.');
            }

            $chk = $conn->prepare("SELECT id, action, admin_id FROM activity_logs WHERE id = ? LIMIT 1");
            $chk->bind_param('i', $logId);
            $chk->execute();
            $targetLog = $chk->get_result()->fetch_assoc();
            if (!$targetLog) {
                throw new Exception('Không tìm thấy bản ghi nhật ký.');
            }

            $del = $conn->prepare("DELETE FROM activity_logs WHERE id = ?");
            $del->bind_param('i', $logId);
            $del->execute();

            log_activity($conn, $adminId, 'DELETE_LOG', "Xóa bản ghi nhật ký #{$logId} (action: {$targetLog['action']}).");
            $success = "Đã xóa bản ghi nhật ký #{$logId}.";
        } elseif ($postAction === 'cleanup_logs') {
            $mode = $_POST['cleanup_mode'] ?? 'days';

            if ($mode === 'before_date') {
                $beforeDate = trim($_POST['before_date'] ?? '');
                if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $beforeDate)) {
                    throw new Exception('Ngày mốc không hợp lệ.');
                }
                $cutoff = $beforeDate . ' 00:00:00';
                $stmt = $conn->prepare("DELETE FROM activity_logs WHERE created_at < ?");
                $stmt->bind_param('s', $cutoff);
                $stmt->execute();
                $deleted = $stmt->affected_rows;

                log_activity($conn, $adminId, 'CLEANUP_LOGS', "Dọn dẹp {$deleted} nhật ký trước ngày " . date('d/m/Y', strtotime($beforeDate)) . ".");
                $success = "Đã dọn dẹp {$deleted} bản ghi nhật ký trước ngày " . date('d/m/Y', strtotime($beforeDate)) . ".";
            } else {
                $days = (int)($_POST['days'] ?? 30);
                if (!in_array($days, [7, 30, 60, 90, 180, 365], true)) {
                    throw new Exception('Khoảng thời gian dọn dẹp không hợp lệ.');
                }
                $stmt = $conn->prepare("DELETE FROM activity_logs WHERE created_at < DATE_SUB(NOW(), INTERVAL ? DAY)");
                $stmt->bind_param('i', $days);
                $stmt->execute();
                $deleted = $stmt->affected_rows;

                log_activity($conn, $adminId, 'CLEANUP_LOGS', "Dọn dẹp {$deleted} nhật ký cũ hơn {$days} ngày.");
                $success = "Đã dọn dẹp {$deleted} bản ghi nhật ký cũ hơn {$days} ngày.";
            }
        } else {
            throw new Exception('Thao tác không hợp lệ.');
        }
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
}

// Tham số lọc & tìm kiếm
$keyword  = trim($_GET['q'] ?? '');
$filterAdminId = (int)($_GET['admin_id'] ?? 0);
$filterAction  = trim($_GET['action'] ?? '');
$filterGroup   = trim($_GET['group'] ?? '');
$fromDate = trim($_GET['from_date'] ?? '');
$toDate   = trim($_GET['to_date'] ?? '');
$quick    = trim($_GET['quick'] ?? '');
$activeTab = ($_GET['tab'] ?? 'logs') === 'summary' ? 'summary' : 'logs';

if ($quick === 'today') {
    $fromDate = date('Y-m-d');
    $toDate   = date('Y-m-d');
} elseif ($quick === '7days') {
    $fromDate = date('Y-m-d', strtotime('-6 days'));
    $toDate   = date('Y-m-d');
} elseif ($quick === 'month') {
    $fromDate = date('Y-m-01');
    $toDate   = date('Y-m-d');
}

if ($fromDate !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $fromDate)) {
    $fromDate = '';
}
if ($toDate !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $toDate)) {
    $toDate = '';
}

$perPage = (int)($_GET['per_page'] ?? 20);
if (!in_array($perPage, [15, 20, 30, 50, 100], true)) {
    $perPage = 20;
}
$page = max(1, (int)($_GET['page'] ?? 1));

// Xây dựng câu truy vấn WHERE
$conditions = ['1 = 1'];
$params = [];
$types = '';

if ($keyword !== '') {
    $conditions[] = "(a.fullname LIKE ? OR a.username LIKE ? OR l.action LIKE ? OR l.description LIKE ? OR l.ip_address LIKE ?)";
    $like = '%' . $keyword . '%';
    for ($k = 0; $k < 5; $k++) {
        $params[] = $like;
        $types .= 's';
    }
}

if ($filterAdminId > 0) {
    $conditions[] = "l.admin_id = ?";
    $params[] = $filterAdminId;
    $types .= 'i';
}

if ($filterAction !== '') {
    $conditions[] = "l.action = ?";
    $params[] = $filterAction;
    $types .= 's';
}

if ($filterGroup !== '') {
    $groupActions = get_group_actions($filterGroup);
    if (!empty($groupActions)) {
        $placeholders = implode(',', array_fill(0, count($groupActions), '?'));
        $conditions[] = "l.action IN ({$placeholders})";
        foreach ($groupActions as $ga) {
            $params[] = $ga;
            $types .= 's';
        }
    }
}

if ($fromDate !== '') {
    $conditions[] = "l.created_at >= ?";
    $params[] = $fromDate . ' 00:00:00';
    $types .= 's';
}

if ($toDate !== '') {
    $conditions[] = "l.created_at <= ?";
    $params[] = $toDate . ' 23:59:59';
    $types .= 's';
}

$whereSql = implode(' AND ', $conditions);

// XUẤT CSV THEO BỘ LỌC HIỆN TẠI
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    $exportSql = "
        SELECT
            l.id,
            l.created_at,
            a.fullname,
            a.username,
            COALESCE(r.name, 'Chưa phân quyền') AS role_name,
            l.action,
            l.description,
            l.ip_address
        FROM activity_logs l
        LEFT JOIN admins a ON a.id = l.admin_id
        LEFT JOIN admin_roles ar ON ar.admin_id = a.id
        LEFT JOIN roles r ON r.id = ar.role_id
        WHERE {$whereSql}
        ORDER BY l.created_at DESC, l.id DESC
    ";
    $stmtExp = $conn->prepare($exportSql);
    if ($types !== '') {
        $stmtExp->bind_param($types, ...$params);
    }
    $stmtExp->execute();
    $expRes = $stmtExp->get_result();

    log_activity($conn, $adminId, 'EXPORT_LOGS', 'Xuất danh sách nhật ký hoạt động ra file CSV (' . $expRes->num_rows . ' dòng).');

    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="nhat-ky-he-thong-' . date('Ymd-His') . '.csv"');
    echo "\xEF\xBB\xBF";
    $out = fopen('php://output', 'w');
    fputcsv($out, ['ID', 'Thời gian', 'Họ tên', 'Tên đăng nhập', 'Vai trò', 'Mã hành động', 'Loại thao tác', 'Mô tả chi tiết', 'Địa chỉ IP']);
    while ($row = $expRes->fetch_assoc()) {
        $meta = get_log_action_meta($row['action']);
        fputcsv($out, [
            $row['id'],
            date('d/m/Y H:i:s', strtotime($row['created_at'])),
            $row['fullname'] ?? 'Không rõ',
            $row['username'] ?? '',
            $row['role_name'],
            $row['action'],
            $meta['label'],
            $row['description'] ?? '',
            $row['ip_address'] ?? '',
        ]);
    }
    fclose($out);
    exit;
}

// Thống kê KPI tổng quan
$kpiTotal = (int)$conn->query("SELECT COUNT(*) AS total FROM activity_logs")->fetch_assoc()['total'];
$kpiToday = (int)$conn->query("SELECT COUNT(*) AS total FROM activity_logs WHERE DATE(created_at) = CURDATE()")->fetch_assoc()['total'];
$kpiActiveAdminsToday = (int)$conn->query("SELECT COUNT(DISTINCT admin_id) AS total FROM activity_logs WHERE DATE(created_at) = CURDATE()")->fetch_assoc()['total'];
$latestRow = $conn->query("
    SELECT l.created_at, l.action, a.fullname
    FROM activity_logs l
    LEFT JOIN admins a ON a.id = l.admin_id
    ORDER BY l.created_at DESC, l.id DESC
    LIMIT 1
")->fetch_assoc();

// Danh sách tài khoản cho bộ lọc
$adminsList = $conn->query("
    SELECT a.id, a.fullname, a.username, a.status, COALESCE(r.name, 'Chưa phân quyền') AS role_name
    FROM admins a
    LEFT JOIN admin_roles ar ON ar.admin_id = a.id
    LEFT JOIN roles r ON r.id = ar.role_id
    ORDER BY a.fullname ASC
")->fetch_all(MYSQLI_ASSOC);

// Danh sách hành động đang có trong hệ thống
$distinctActions = $conn->query("
    SELECT DISTINCT action
    FROM activity_logs
    ORDER BY action ASC
")->fetch_all(MYSQLI_ASSOC);

// Đếm tổng số dòng phù hợp bộ lọc
$countSql = "
    SELECT COUNT(*) AS total
    FROM activity_logs l
    LEFT JOIN admins a ON a.id = l.admin_id
    WHERE {$whereSql}
";
$stmtCount = $conn->prepare($countSql);
if ($types !== '') {
    $stmtCount->bind_param($types, ...$params);
}
$stmtCount->execute();
$totalRows = (int)$stmtCount->get_result()->fetch_assoc()['total'];

$totalPages = max(1, (int)ceil($totalRows / $perPage));
if ($page > $totalPages) {
    $page = $totalPages;
}
$offset = ($page - 1) * $perPage;

// Lấy dữ liệu nhật ký phân trang
$listSql = "
    SELECT
        l.*,
        a.fullname,
        a.username,
        a.status AS admin_status,
        COALESCE(r.name, 'Chưa phân quyền') AS role_name
    FROM activity_logs l
    LEFT JOIN admins a ON a.id = l.admin_id
    LEFT JOIN admin_roles ar ON ar.admin_id = a.id
    LEFT JOIN roles r ON r.id = ar.role_id
    WHERE {$whereSql}
    ORDER BY l.created_at DESC, l.id DESC
    LIMIT ?, ?
";
$stmtList = $conn->prepare($listSql);
$listTypes = $types . 'ii';
$listParams = $params;
$listParams[] = $offset;
$listParams[] = $perPage;
$stmtList->bind_param($listTypes, ...$listParams);
$stmtList->execute();
$logs = $stmtList->get_result()->fetch_all(MYSQLI_ASSOC);

// Tổng hợp hoạt động theo từng tài khoản (Tab 2)
$accountSummary = $conn->query("
    SELECT
        a.id,
        a.fullname,
        a.username,
        a.status,
        COALESCE(r.name, 'Chưa phân quyền') AS role_name,
        COUNT(l.id) AS total_actions,
        SUM(CASE WHEN DATE(l.created_at) = CURDATE() THEN 1 ELSE 0 END) AS today_actions,
        MAX(l.created_at) AS last_activity_at,
        (
            SELECT l2.action
            FROM activity_logs l2
            WHERE l2.admin_id = a.id
            ORDER BY l2.created_at DESC, l2.id DESC
            LIMIT 1
        ) AS last_action,
        (
            SELECT l2.description
            FROM activity_logs l2
            WHERE l2.admin_id = a.id
            ORDER BY l2.created_at DESC, l2.id DESC
            LIMIT 1
        ) AS last_description,
        (
            SELECT l2.ip_address
            FROM activity_logs l2
            WHERE l2.admin_id = a.id
            ORDER BY l2.created_at DESC, l2.id DESC
            LIMIT 1
        ) AS last_ip
    FROM admins a
    LEFT JOIN admin_roles ar ON ar.admin_id = a.id
    LEFT JOIN roles r ON r.id = ar.role_id
    LEFT JOIN activity_logs l ON l.admin_id = a.id
    GROUP BY a.id, a.fullname, a.username, a.status, r.name
    ORDER BY last_activity_at DESC, a.id ASC
")->fetch_all(MYSQLI_ASSOC);

// Hàm tạo URL giữ nguyên filter hiện tại
function build_logs_url(array $overrides = []): string {
    $query = [
        'q'         => $_GET['q'] ?? '',
        'admin_id'  => $_GET['admin_id'] ?? '',
        'action'    => $_GET['action'] ?? '',
        'group'     => $_GET['group'] ?? '',
        'from_date' => $_GET['from_date'] ?? '',
        'to_date'   => $_GET['to_date'] ?? '',
        'quick'     => $_GET['quick'] ?? '',
        'per_page'  => $_GET['per_page'] ?? '',
        'tab'       => $_GET['tab'] ?? '',
    ];
    foreach ($overrides as $k => $v) {
        if ($v === null || $v === '') {
            unset($query[$k]);
        } else {
            $query[$k] = $v;
        }
    }
    $query = array_filter($query, fn($v) => $v !== '' && $v !== null);
    return 'activity_logs.php' . (!empty($query) ? ('?' . http_build_query($query)) : '');
}
?>
<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Quản lý nhật ký hệ thống - Lumi Dress</title>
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

        <a href="roles.php" class="system-nav-item">
            <i class="fas fa-user-shield"></i>
            <span>Quản lý phân quyền</span>
        </a>

        <a href="activity_logs.php" class="system-nav-item active">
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
                <h3 class="system-heading">Quản lý nhật ký hệ thống</h3>
                <p class="system-subtitle">
                    Theo dõi chi tiết tài khoản thực hiện, thời gian, hành động, địa chỉ IP và kiểm soát lịch sử vận hành.
                </p>
            </div>
            <div class="system-head-actions">
                <a href="<?= htmlspecialchars(build_logs_url(['export' => 'csv'])) ?>" class="btn-system-outline">
                    <i class="fas fa-file-csv"></i> Xuất CSV
                </a>
                <button type="button" class="btn-system-danger-outline" data-bs-toggle="modal" data-bs-target="#cleanupModal">
                    <i class="fas fa-broom"></i> Dọn dẹp nhật ký cũ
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
                    <i class="fas fa-database"></i>
                </div>
                <div class="log-kpi-info">
                    <small>Tổng số nhật ký</small>
                    <strong><?= number_format($kpiTotal) ?></strong>
                    <span>Toàn bộ lịch sử lưu trữ</span>
                </div>
            </div>

            <div class="log-kpi-card">
                <div class="log-kpi-icon green">
                    <i class="fas fa-calendar-day"></i>
                </div>
                <div class="log-kpi-info">
                    <small>Hoạt động hôm nay</small>
                    <strong><?= number_format($kpiToday) ?></strong>
                    <span>Ngày <?= date('d/m/Y') ?></span>
                </div>
            </div>

            <div class="log-kpi-card">
                <div class="log-kpi-icon blue">
                    <i class="fas fa-user-check"></i>
                </div>
                <div class="log-kpi-info">
                    <small>Tài khoản hoạt động hôm nay</small>
                    <strong><?= number_format($kpiActiveAdminsToday) ?></strong>
                    <span>Nhân sự có thao tác</span>
                </div>
            </div>

            <div class="log-kpi-card">
                <div class="log-kpi-icon amber">
                    <i class="fas fa-clock-rotate-left"></i>
                </div>
                <div class="log-kpi-info">
                    <small>Hoạt động gần nhất</small>
                    <?php if ($latestRow): ?>
                        <strong style="font-size:17px;"><?= date('H:i:s d/m/Y', strtotime($latestRow['created_at'])) ?></strong>
                        <span><?= htmlspecialchars($latestRow['fullname'] ?? 'Hệ thống') ?> · <?= htmlspecialchars(get_log_action_meta($latestRow['action'])['label']) ?></span>
                    <?php else: ?>
                        <strong style="font-size:17px;">Chưa có</strong>
                        <span>Chưa ghi nhận thao tác</span>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <!-- TABS NGANG -->
        <div class="account-tabs">
            <button type="button"
                    class="account-tab <?= $activeTab === 'logs' ? 'active' : '' ?>"
                    id="tabLogs"
                    onclick="switchLogTab('logs')">
                <i class="fas fa-list-ul me-2"></i>
                Nhật ký chi tiết (<?= number_format($totalRows) ?>)
            </button>

            <button type="button"
                    class="account-tab <?= $activeTab === 'summary' ? 'active' : '' ?>"
                    id="tabSummary"
                    onclick="switchLogTab('summary')">
                <i class="fas fa-user-clock me-2"></i>
                Tổng hợp theo tài khoản (<?= count($accountSummary) ?>)
            </button>
        </div>

        <!-- TAB 1: DANH SÁCH NHẬT KÝ CHI TIẾT -->
        <div id="panelLogs" class="tab-content-panel <?= $activeTab === 'logs' ? 'active' : '' ?>">

            <!-- Bộ lọc nhanh -->
            <div class="log-quick-pills">
                <a href="activity_logs.php"
                   class="log-quick-pill <?= ($quick === '' && $filterGroup === '' && $fromDate === '' && $toDate === '' && $filterAdminId === 0 && $filterAction === '' && $keyword === '') ? 'active' : '' ?>">
                    <i class="fas fa-layer-group"></i> Tất cả
                </a>
                <a href="<?= htmlspecialchars(build_logs_url(['quick' => 'today', 'from_date' => null, 'to_date' => null])) ?>"
                   class="log-quick-pill <?= $quick === 'today' ? 'active' : '' ?>">
                    <i class="fas fa-sun"></i> Hôm nay
                </a>
                <a href="<?= htmlspecialchars(build_logs_url(['quick' => '7days', 'from_date' => null, 'to_date' => null])) ?>"
                   class="log-quick-pill <?= $quick === '7days' ? 'active' : '' ?>">
                    <i class="fas fa-calendar-week"></i> 7 ngày qua
                </a>
                <a href="<?= htmlspecialchars(build_logs_url(['quick' => 'month', 'from_date' => null, 'to_date' => null])) ?>"
                   class="log-quick-pill <?= $quick === 'month' ? 'active' : '' ?>">
                    <i class="fas fa-calendar"></i> Tháng này
                </a>
                <a href="<?= htmlspecialchars(build_logs_url(['group' => $filterGroup === 'auth' ? null : 'auth', 'action' => null])) ?>"
                   class="log-quick-pill <?= $filterGroup === 'auth' ? 'active' : '' ?>">
                    <i class="fas fa-right-to-bracket"></i> Đăng nhập / Tài khoản
                </a>
                <a href="<?= htmlspecialchars(build_logs_url(['group' => $filterGroup === 'rental' ? null : 'rental', 'action' => null])) ?>"
                   class="log-quick-pill <?= $filterGroup === 'rental' ? 'active' : '' ?>">
                    <i class="fas fa-file-signature"></i> Phiếu thuê
                </a>
                <a href="<?= htmlspecialchars(build_logs_url(['group' => $filterGroup === 'payment' ? null : 'payment', 'action' => null])) ?>"
                   class="log-quick-pill <?= $filterGroup === 'payment' ? 'active' : '' ?>">
                    <i class="fas fa-wallet"></i> Thanh toán
                </a>
                <a href="<?= htmlspecialchars(build_logs_url(['group' => $filterGroup === 'system' ? null : 'system', 'action' => null])) ?>"
                   class="log-quick-pill <?= $filterGroup === 'system' ? 'active' : '' ?>">
                    <i class="fas fa-shield-halved"></i> Hệ thống
                </a>
            </div>

            <!-- Form lọc chi tiết -->
            <div class="log-filter-card">
                <form method="GET" action="activity_logs.php" class="row g-3 align-items-end">
                    <div class="col-lg-3 col-md-6">
                        <label class="form-label fw-semibold small mb-1">Từ khóa tìm kiếm</label>
                        <div class="input-group input-group-sm">
                            <span class="input-group-text bg-white"><i class="fas fa-search text-muted"></i></span>
                            <input type="text" name="q" class="form-control"
                                   placeholder="Tên, username, mô tả, IP..."
                                   value="<?= htmlspecialchars($keyword) ?>">
                        </div>
                    </div>

                    <div class="col-lg-2 col-md-6">
                        <label class="form-label fw-semibold small mb-1">Tài khoản thực hiện</label>
                        <select name="admin_id" class="form-select form-select-sm">
                            <option value="0">-- Tất cả tài khoản --</option>
                            <?php foreach ($adminsList as $adm): ?>
                                <option value="<?= (int)$adm['id'] ?>" <?= $filterAdminId === (int)$adm['id'] ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($adm['fullname']) ?> (@<?= htmlspecialchars($adm['username']) ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="col-lg-2 col-md-6">
                        <label class="form-label fw-semibold small mb-1">Hành động</label>
                        <select name="action" class="form-select form-select-sm">
                            <option value="">-- Tất cả hành động --</option>
                            <?php foreach ($distinctActions as $actRow):
                                $actCode = $actRow['action'];
                                $meta = get_log_action_meta($actCode);
                            ?>
                                <option value="<?= htmlspecialchars($actCode) ?>" <?= $filterAction === $actCode ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($meta['label']) ?> (<?= htmlspecialchars($actCode) ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="col-lg-2 col-md-4">
                        <label class="form-label fw-semibold small mb-1">Từ ngày</label>
                        <input type="date" name="from_date" class="form-control form-control-sm"
                               value="<?= htmlspecialchars($fromDate) ?>">
                    </div>

                    <div class="col-lg-2 col-md-4">
                        <label class="form-label fw-semibold small mb-1">Đến ngày</label>
                        <input type="date" name="to_date" class="form-control form-control-sm"
                               value="<?= htmlspecialchars($toDate) ?>">
                    </div>

                    <div class="col-lg-1 col-md-4">
                        <label class="form-label fw-semibold small mb-1">Hiển thị</label>
                        <select name="per_page" class="form-select form-select-sm">
                            <?php foreach ([15, 20, 30, 50, 100] as $pp): ?>
                                <option value="<?= $pp ?>" <?= $perPage === $pp ? 'selected' : '' ?>><?= $pp ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <?php if ($filterGroup !== ''): ?>
                        <input type="hidden" name="group" value="<?= htmlspecialchars($filterGroup) ?>">
                    <?php endif; ?>

                    <div class="col-12 d-flex justify-content-end gap-2 pt-1">
                        <a href="activity_logs.php" class="btn btn-sm btn-light border">
                            <i class="fas fa-rotate-left me-1"></i> Đặt lại
                        </a>
                        <button type="submit" class="btn btn-sm btn-create-account">
                            <i class="fas fa-filter me-1"></i> Lọc nhật ký
                        </button>
                    </div>
                </form>
            </div>

            <!-- Bảng dữ liệu -->
            <div class="card shadow-sm">
                <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
                    <h5 class="mb-0 fw-bold" style="font-size:18px;">
                        <i class="fas fa-clipboard-list me-2"></i>
                        Danh sách nhật ký hoạt động
                    </h5>
                    <span class="badge bg-white text-dark border">
                        Tìm thấy <?= number_format($totalRows) ?> bản ghi
                    </span>
                </div>

                <div class="card-body">
                    <div class="table-responsive">
                        <table class="table table-bordered table-hover align-middle mb-0">
                            <thead class="table-light">
                                <tr>
                                    <th class="text-center" style="width:70px;">ID</th>
                                    <th style="width:165px;">Thời gian</th>
                                    <th style="width:230px;">Tài khoản</th>
                                    <th style="width:205px;">Hành động</th>
                                    <th>Nội dung chi tiết</th>
                                    <th class="text-center" style="width:130px;">Địa chỉ IP</th>
                                    <th class="text-center" style="width:110px;">Thao tác</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (!empty($logs)): ?>
                                    <?php foreach ($logs as $row):
                                        $meta = get_log_action_meta($row['action']);
                                        $rel  = format_relative_time($row['created_at']);
                                        $detailPayload = [
                                            'id'          => (int)$row['id'],
                                            'time'        => date('d/m/Y H:i:s', strtotime($row['created_at'])),
                                            'relative'    => $rel,
                                            'fullname'    => $row['fullname'] ?? 'Không rõ',
                                            'username'    => $row['username'] ?? '',
                                            'role'        => $row['role_name'] ?? 'Chưa phân quyền',
                                            'status'      => isset($row['admin_status']) ? ((int)$row['admin_status'] === 1 ? 'Đang hoạt động' : 'Đã khóa') : 'Không rõ',
                                            'action'      => $row['action'],
                                            'actionLabel' => $meta['label'],
                                            'description' => $row['description'] ?? '—',
                                            'ip'          => $row['ip_address'] ?? '—',
                                        ];
                                    ?>
                                        <tr>
                                            <td class="text-center fw-semibold text-muted">
                                                #<?= (int)$row['id'] ?>
                                            </td>
                                            <td class="log-time-cell">
                                                <strong><?= date('H:i:s', strtotime($row['created_at'])) ?></strong>
                                                <small>
                                                    <?= date('d/m/Y', strtotime($row['created_at'])) ?>
                                                    <?php if ($rel !== ''): ?>
                                                        · <span class="text-primary"><?= htmlspecialchars($rel) ?></span>
                                                    <?php endif; ?>
                                                </small>
                                            </td>
                                            <td class="log-actor-cell">
                                                <strong>
                                                    <a href="<?= htmlspecialchars(build_logs_url(['admin_id' => (int)$row['admin_id'], 'page' => null])) ?>"
                                                       class="text-decoration-none text-dark"
                                                       title="Lọc nhật ký theo tài khoản này">
                                                        <?= htmlspecialchars($row['fullname'] ?? 'Tài khoản đã xóa') ?>
                                                    </a>
                                                </strong>
                                                <div class="log-actor-meta">
                                                    <span>@<?= htmlspecialchars($row['username'] ?? 'unknown') ?></span>
                                                    <span class="log-role-tag"><?= htmlspecialchars($row['role_name']) ?></span>
                                                    <?php if (isset($row['admin_status']) && (int)$row['admin_status'] === 0): ?>
                                                        <span class="badge bg-danger" style="font-size:10px;">Đã khóa</span>
                                                    <?php endif; ?>
                                                </div>
                                            </td>
                                            <td>
                                                <span class="log-action-badge <?= htmlspecialchars($meta['badge']) ?>">
                                                    <i class="fas <?= htmlspecialchars($meta['icon']) ?>"></i>
                                                    <?= htmlspecialchars($meta['label']) ?>
                                                </span>
                                                <span class="log-action-code"><?= htmlspecialchars($row['action']) ?></span>
                                            </td>
                                            <td>
                                                <?= htmlspecialchars($row['description'] ?: 'Không có mô tả chi tiết.') ?>
                                            </td>
                                            <td class="text-center">
                                                <span class="log-ip-badge"><?= htmlspecialchars($row['ip_address'] ?: '—') ?></span>
                                            </td>
                                            <td class="text-center text-nowrap">
                                                <button type="button"
                                                        class="btn btn-sm btn-outline-primary me-1"
                                                        title="Xem chi tiết"
                                                        onclick='openLogDetail(<?= json_encode($detailPayload, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>)'>
                                                    <i class="fas fa-eye"></i>
                                                </button>
                                                <form method="POST"
                                                      class="d-inline"
                                                      onsubmit="return confirm('Bạn có chắc muốn xóa bản ghi nhật ký #<?= (int)$row['id'] ?>?')">
                                                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                                                    <input type="hidden" name="post_action" value="delete_single">
                                                    <input type="hidden" name="log_id" value="<?= (int)$row['id'] ?>">
                                                    <button type="submit" class="btn btn-sm btn-outline-danger" title="Xóa nhật ký">
                                                        <i class="fas fa-trash"></i>
                                                    </button>
                                                </form>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <tr>
                                        <td colspan="7" class="text-center text-muted py-4">
                                            <i class="fas fa-inbox fa-2x mb-2 d-block opacity-50"></i>
                                            Không tìm thấy bản ghi nhật ký nào phù hợp với điều kiện lọc.
                                        </td>
                                    </tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>

                    <?php if ($totalPages > 1): ?>
                        <div class="system-pagination">
                            <div class="text-muted small">
                                Trang <strong><?= $page ?></strong> / <?= $totalPages ?>
                                (hiển thị <?= count($logs) ?> / <?= number_format($totalRows) ?> bản ghi)
                            </div>
                            <div class="system-pagination-links">
                                <?php if ($page > 1): ?>
                                    <a href="<?= htmlspecialchars(build_logs_url(['page' => $page - 1])) ?>" title="Trang trước">
                                        <i class="fas fa-chevron-left"></i>
                                    </a>
                                <?php else: ?>
                                    <span class="disabled"><i class="fas fa-chevron-left"></i></span>
                                <?php endif; ?>

                                <?php
                                $startPage = max(1, $page - 2);
                                $endPage   = min($totalPages, $page + 2);
                                if ($startPage > 1) {
                                    echo '<a href="' . htmlspecialchars(build_logs_url(['page' => 1])) . '">1</a>';
                                    if ($startPage > 2) echo '<span class="disabled">...</span>';
                                }
                                for ($i = $startPage; $i <= $endPage; $i++):
                                ?>
                                    <a href="<?= htmlspecialchars(build_logs_url(['page' => $i])) ?>"
                                       class="<?= $i === $page ? 'active' : '' ?>">
                                        <?= $i ?>
                                    </a>
                                <?php endfor;
                                if ($endPage < $totalPages) {
                                    if ($endPage < $totalPages - 1) echo '<span class="disabled">...</span>';
                                    echo '<a href="' . htmlspecialchars(build_logs_url(['page' => $totalPages])) . '">' . $totalPages . '</a>';
                                }
                                ?>

                                <?php if ($page < $totalPages): ?>
                                    <a href="<?= htmlspecialchars(build_logs_url(['page' => $page + 1])) ?>" title="Trang sau">
                                        <i class="fas fa-chevron-right"></i>
                                    </a>
                                <?php else: ?>
                                    <span class="disabled"><i class="fas fa-chevron-right"></i></span>
                                <?php endif; ?>
                            </div>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <!-- TAB 2: TỔNG HỢP HOẠT ĐỘNG THEO TÀI KHOẢN -->
        <div id="panelSummary" class="tab-content-panel <?= $activeTab === 'summary' ? 'active' : '' ?>">
            <div class="card shadow-sm">
                <div class="card-header">
                    <h5 class="mb-0 fw-bold" style="font-size:18px;">
                        <i class="fas fa-user-clock me-2"></i>
                        Thống kê hoạt động theo từng tài khoản
                    </h5>
                </div>
                <div class="card-body">
                    <div class="table-responsive">
                        <table class="table table-bordered table-hover align-middle mb-0">
                            <thead class="table-light">
                                <tr>
                                    <th>Tài khoản</th>
                                    <th>Vai trò</th>
                                    <th class="text-center">Trạng thái</th>
                                    <th class="text-center">Hôm nay</th>
                                    <th class="text-center">Tổng thao tác</th>
                                    <th>Hoạt động gần nhất</th>
                                    <th style="width:170px;">Thời điểm gần nhất</th>
                                    <th class="text-center">Xem log</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($accountSummary as $acc):
                                    $lastMeta = !empty($acc['last_action']) ? get_log_action_meta($acc['last_action']) : null;
                                ?>
                                    <tr>
                                        <td>
                                            <strong><?= htmlspecialchars($acc['fullname']) ?></strong>
                                            <div class="text-muted small">@<?= htmlspecialchars($acc['username']) ?></div>
                                        </td>
                                        <td>
                                            <span class="log-role-tag"><?= htmlspecialchars($acc['role_name']) ?></span>
                                        </td>
                                        <td class="text-center">
                                            <?php if ((int)$acc['status'] === 1): ?>
                                                <span class="badge bg-success">Đang hoạt động</span>
                                            <?php else: ?>
                                                <span class="badge bg-danger">Đã khóa</span>
                                            <?php endif; ?>
                                        </td>
                                        <td class="text-center">
                                            <span class="badge bg-primary rounded-pill"><?= number_format((int)$acc['today_actions']) ?></span>
                                        </td>
                                        <td class="text-center fw-bold">
                                            <?= number_format((int)$acc['total_actions']) ?>
                                        </td>
                                        <td>
                                            <?php if ($lastMeta): ?>
                                                <span class="log-action-badge <?= htmlspecialchars($lastMeta['badge']) ?> mb-1">
                                                    <i class="fas <?= htmlspecialchars($lastMeta['icon']) ?>"></i>
                                                    <?= htmlspecialchars($lastMeta['label']) ?>
                                                </span>
                                                <div class="small text-muted">
                                                    <?= htmlspecialchars($acc['last_description'] ?: '—') ?>
                                                    <?php if (!empty($acc['last_ip'])): ?>
                                                        · IP: <code><?= htmlspecialchars($acc['last_ip']) ?></code>
                                                    <?php endif; ?>
                                                </div>
                                            <?php else: ?>
                                                <span class="text-muted">Chưa có hoạt động</span>
                                            <?php endif; ?>
                                        </td>
                                        <td class="log-time-cell">
                                            <?php if (!empty($acc['last_activity_at'])): ?>
                                                <strong><?= date('H:i:s', strtotime($acc['last_activity_at'])) ?></strong>
                                                <small><?= date('d/m/Y', strtotime($acc['last_activity_at'])) ?></small>
                                            <?php else: ?>
                                                <span class="text-muted">—</span>
                                            <?php endif; ?>
                                        </td>
                                        <td class="text-center">
                                            <a href="activity_logs.php?admin_id=<?= (int)$acc['id'] ?>" class="btn btn-sm btn-outline-primary">
                                                <i class="fas fa-magnifying-glass me-1"></i> Lọc xem
                                            </a>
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

<!-- MODAL CHI TIẾT NHẬT KÝ -->
<div class="modal fade" id="logDetailModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <div class="modal-content">
            <div class="modal-header" style="background:#F0EFF9; color:#5B51A6;">
                <h5 class="modal-title fw-bold">
                    <i class="fas fa-circle-info me-2"></i>
                    Chi tiết nhật ký hoạt động <span id="md_log_id"></span>
                </h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Đóng"></button>
            </div>
            <div class="modal-body">
                <div class="log-detail-grid">
                    <div class="log-detail-label">Thời điểm thực hiện</div>
                    <div id="md_time">—</div>

                    <div class="log-detail-label">Tài khoản</div>
                    <div id="md_actor">—</div>

                    <div class="log-detail-label">Vai trò / Trạng thái</div>
                    <div id="md_role_status">—</div>

                    <div class="log-detail-label">Hành động</div>
                    <div id="md_action">—</div>

                    <div class="log-detail-label">Địa chỉ IP</div>
                    <div><span class="log-ip-badge" id="md_ip">—</span></div>

                    <div class="log-detail-label">Mô tả chi tiết</div>
                    <div id="md_description" class="p-3 bg-light rounded border">—</div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-light border" data-bs-dismiss="modal">Đóng</button>
            </div>
        </div>
    </div>
</div>

<!-- MODAL DỌN DẸP NHẬT KÝ CŨ -->
<div class="modal fade" id="cleanupModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form method="POST" class="modal-content" onsubmit="return confirm('Các bản ghi nhật ký cũ sẽ bị xóa vĩnh viễn và thao tác này sẽ được ghi nhận vào nhật ký hệ thống. Tiếp tục?')">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
            <input type="hidden" name="post_action" value="cleanup_logs">

            <div class="modal-header" style="background:#FDECEF; color:#C0304C;">
                <h5 class="modal-title fw-bold">
                    <i class="fas fa-broom me-2"></i>
                    Dọn dẹp nhật ký hệ thống
                </h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Đóng"></button>
            </div>
            <div class="modal-body">
                <p class="text-muted small mb-3">
                    Chọn mốc thời gian để xóa các bản ghi nhật ký cũ, giúp tối ưu dung lượng cơ sở dữ liệu.
                </p>

                <div class="mb-3">
                    <label class="form-label fw-semibold">Phương thức dọn dẹp</label>
                    <select name="cleanup_mode" id="cleanupMode" class="form-select" onchange="toggleCleanupMode()">
                        <option value="days">Xóa nhật ký cũ hơn số ngày</option>
                        <option value="before_date">Xóa nhật ký trước ngày cụ thể</option>
                    </select>
                </div>

                <div class="mb-3" id="cleanupDaysWrap">
                    <label class="form-label fw-semibold">Giữ lại nhật ký trong vòng</label>
                    <select name="days" class="form-select">
                        <option value="30" selected>30 ngày gần nhất (xóa cũ hơn 30 ngày)</option>
                        <option value="60">60 ngày gần nhất (xóa cũ hơn 60 ngày)</option>
                        <option value="90">90 ngày gần nhất (xóa cũ hơn 90 ngày)</option>
                        <option value="180">180 ngày gần nhất (xóa cũ hơn 180 ngày)</option>
                        <option value="365">365 ngày gần nhất (xóa cũ hơn 1 năm)</option>
                        <option value="7">7 ngày gần nhất (xóa cũ hơn 7 ngày)</option>
                    </select>
                </div>

                <div class="mb-3 d-none" id="cleanupDateWrap">
                    <label class="form-label fw-semibold">Xóa tất cả nhật ký trước ngày</label>
                    <input type="date" name="before_date" class="form-control" max="<?= date('Y-m-d') ?>" value="<?= date('Y-m-d', strtotime('-30 days')) ?>">
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-light border" data-bs-dismiss="modal">Hủy</button>
                <button type="submit" class="btn btn-danger">
                    <i class="fas fa-trash-can me-1"></i> Thực hiện dọn dẹp
                </button>
            </div>
        </form>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script>
function switchLogTab(tab) {
    document.getElementById('panelLogs').classList.toggle('active', tab === 'logs');
    document.getElementById('panelSummary').classList.toggle('active', tab === 'summary');
    document.getElementById('tabLogs').classList.toggle('active', tab === 'logs');
    document.getElementById('tabSummary').classList.toggle('active', tab === 'summary');
}

function toggleCleanupMode() {
    const mode = document.getElementById('cleanupMode').value;
    document.getElementById('cleanupDaysWrap').classList.toggle('d-none', mode !== 'days');
    document.getElementById('cleanupDateWrap').classList.toggle('d-none', mode !== 'before_date');
}

function openLogDetail(data) {
    document.getElementById('md_log_id').textContent = '#' + data.id;
    document.getElementById('md_time').innerHTML =
        '<strong>' + escapeHtml(data.time) + '</strong>' +
        (data.relative ? ' <span class="text-muted">(' + escapeHtml(data.relative) + ')</span>' : '');
    document.getElementById('md_actor').innerHTML =
        '<strong>' + escapeHtml(data.fullname) + '</strong> <span class="text-muted">(@' + escapeHtml(data.username) + ')</span>';
    document.getElementById('md_role_status').textContent = data.role + ' · ' + data.status;
    document.getElementById('md_action').innerHTML =
        '<strong>' + escapeHtml(data.actionLabel) + '</strong> <code class="ms-1">' + escapeHtml(data.action) + '</code>';
    document.getElementById('md_ip').textContent = data.ip;
    document.getElementById('md_description').textContent = data.description;

    new bootstrap.Modal(document.getElementById('logDetailModal')).show();
}

function escapeHtml(str) {
    return String(str).replace(/[&<>"']/g, function (m) {
        return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#039;'}[m];
    });
}
</script>
</body>
</html>
