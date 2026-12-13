<?php
session_start();
require_once 'config.php';
if (!empty($_SESSION['admin']['id'])) {
    log_activity($conn, (int)$_SESSION['admin']['id'], 'LOGOUT', 'Đăng xuất khỏi khu vực vận hành (' . ($_SESSION['admin']['username'] ?? '') . ').');
}
session_unset();
session_destroy();
header('Location: '.ADMIN_URL.'login.php');
exit;
?>