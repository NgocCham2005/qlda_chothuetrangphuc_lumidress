
<?php
require_once '../customer_auth.php';

if (empty($_SESSION['customer_id'])) {
    header('Location: login.php');
    exit;
}

$customerId = (int)$_SESSION['customer_id'];
$error = '';
$success = '';
$info = '';

// Xác định tab đang hiển thị
$openRentalId = isset($_GET['rental_id']) ? (int)$_GET['rental_id'] : 0;

$fromProfile = isset($_GET['from_profile'])
    && $_GET['from_profile'] === '1';

$tab = $_GET['tab'] ?? 'profile';

if (!in_array($tab, ['profile', 'password', 'history'], true)) {
    $tab = 'profile';
}

if (empty($_SESSION['profile_csrf'])) {
    $_SESSION['profile_csrf'] = bin2hex(random_bytes(32));
}

// Lấy thông tin khách hàng
$stmt = $conn->prepare(
    "SELECT id, fullname, phone, email, identity_number,
            address, created_at
     FROM customers
     WHERE id = ?
     LIMIT 1"
);

$stmt->bind_param("i", $customerId);
$stmt->execute();

$customer = $stmt->get_result()->fetch_assoc();

if (!$customer) {
    session_unset();
    session_destroy();
    header('Location: login.php');
    exit;
}

// Xử lý cập nhật hồ sơ
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrf = $_POST['csrf_token'] ?? '';

    if (!hash_equals($_SESSION['profile_csrf'], $csrf)) {
        $error = 'Yêu cầu không hợp lệ.';
    } else {
        $action = $_POST['action'] ?? '';

        if ($action === 'update_profile') {
            $fullname = trim($_POST['fullname'] ?? '');
            $phone = trim($_POST['phone'] ?? '');
            $email = trim($_POST['email'] ?? '');
            $identity = trim($_POST['identity_number'] ?? '');
            $address = trim($_POST['address'] ?? '');

            if ($fullname === '' || $phone === '') {
                $error = 'Họ tên và số điện thoại không được để trống.';
            } elseif (!preg_match('/^[\p{L}\s]+$/u', $fullname)) {
                $error = 'Họ tên không hợp lệ.';
            } elseif (!preg_match('/^0[0-9]{9,10}$/', $phone)) {
                $error = 'Số điện thoại phải có 10-11 chữ số và bắt đầu bằng 0.';
            } elseif ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $error = 'Email không đúng định dạng.';
            } elseif (strlen($fullname) > 100 || strlen($phone) > 11 ||
                      strlen($email) > 100 || strlen($identity) > 20 ||
                      strlen($address) > 255) {
                $error = 'Thông tin vượt quá độ dài cho phép.';
            } else {
                $emailDb = $email !== '' ? $email : null;
                $identityDb = $identity !== '' ? $identity : null;

                $check = $conn->prepare(
                    "SELECT id FROM customers
                     WHERE id <> ?
                     AND (
                        phone = ?
                        OR (email IS NOT NULL AND email = ?)
                        OR (identity_number IS NOT NULL AND identity_number = ?)
                     )
                     LIMIT 1"
                );

                $check->bind_param(
                    "isss",
                    $customerId,
                    $phone,
                    $emailDb,
                    $identityDb
                );

                $check->execute();

                if ($check->get_result()->num_rows > 0) {
                    $error = 'Số điện thoại, email hoặc CCCD đã được tài khoản khác sử dụng.';
                } else {
                    $update = $conn->prepare(
                        "UPDATE customers
                         SET fullname = ?, phone = ?, email = ?,
                             identity_number = ?, address = ?
                         WHERE id = ?"
                    );

                    $update->bind_param(
                        "sssssi",
                        $fullname,
                        $phone,
                        $emailDb,
                        $identityDb,
                        $address,
                        $customerId
                    );

                    if ($update->execute()) {
                        if ($update->affected_rows > 0) {
                            $_SESSION['customer_name'] = $fullname;
                            $success = 'Cập nhật thông tin cá nhân thành công!';
                        } else {
                            $info = 'Không có thay đổi nào để lưu.';
                        }

                        $stmt = $conn->prepare(
                            "SELECT id, fullname, phone, email,
                                    identity_number, address, created_at
                             FROM customers WHERE id = ?"
                        );

                        $stmt->bind_param("i", $customerId);
                        $stmt->execute();
                        $customer = $stmt->get_result()->fetch_assoc();
                    } else {
                        $error = 'Không thể cập nhật thông tin.';
                    }
                }
            }
        }

        // Đổi mật khẩu
        if ($action === 'change_password') {
            $currentPassword = $_POST['current_password'] ?? '';
            $newPassword = $_POST['new_password'] ?? '';
            $confirmPassword = $_POST['confirm_password'] ?? '';

            if ($currentPassword === '' || $newPassword === '' || $confirmPassword === '') {
                $error = 'Vui lòng nhập đầy đủ thông tin mật khẩu.';
            } elseif ($currentPassword === $newPassword) {
                $error = 'Mật khẩu hiện tại và mật khẩu mới không được trùng nhau.';
            } elseif (
                strlen($newPassword) < 8 ||
                !preg_match('/[A-Z]/', $newPassword) ||
                !preg_match('/[a-z]/', $newPassword) ||
                !preg_match('/[0-9]/', $newPassword) ||
                !preg_match('/[^A-Za-z0-9]/', $newPassword)
            ) {
                $error = 'Mật khẩu phải có ít nhất 8 ký tự, bao gồm chữ hoa, chữ thường, chữ số và ký tự đặc biệt.';
            } elseif ($newPassword !== $confirmPassword) {
                $error = 'Mật khẩu xác nhận không khớp.';
            } else {
                $checkPassword = $conn->prepare(
                    "SELECT password FROM customers WHERE id = ?"
                );

                $checkPassword->bind_param("i", $customerId);
                $checkPassword->execute();

                $passwordRow = $checkPassword->get_result()->fetch_assoc();
                $storedPassword = $passwordRow['password'];

                $valid = password_verify(
                    $currentPassword,
                    $storedPassword
                ) || hash_equals($storedPassword, $currentPassword);

                if (!$valid) {
                    $error = 'Mật khẩu hiện tại không chính xác.';
                } else {
                    $newHash = password_hash(
                        $newPassword,
                        PASSWORD_DEFAULT
                    );

                    $updatePassword = $conn->prepare(
                        "UPDATE customers SET password = ? WHERE id = ?"
                    );

                    $updatePassword->bind_param(
                        "si",
                        $newHash,
                        $customerId
                    );

                    if ($updatePassword->execute()) {
                        $success = 'Đổi mật khẩu thành công!';
                    } else {
                        $error = 'Không thể đổi mật khẩu.';
                    }
                }
            }
        }
    }
}


function profile_h($value) {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

include 'header.php';
?>

<div class="profile-page">
    <div class="container">

        <!-- PROFILE HEADER -->
        <div class="profile-welcome">
            <div class="profile-avatar">
                <i class="fas fa-user"></i>
            </div>

            <div class="profile-welcome-info">
                <h2><?= profile_h($customer['fullname']) ?></h2>
                <p>
                    <i class="fas fa-user-check"></i>
                    Thành viên Lumi Dress
                </p>
            </div>

            <div class="profile-active">
                <i class="fas fa-circle"></i> Đang hoạt động
            </div>
        </div>

        <?php if ($error): ?>
            <div class="account-alert account-alert-error">
                <?= profile_h($error) ?>
            </div>
        <?php endif; ?>

        <?php if ($info): ?>
            <div class="account-alert account-alert-info">
                <?= profile_h($info) ?>
            </div>
        <?php endif; ?>

        <?php if ($success): ?>
            <div class="account-alert account-alert-success">
                <?= profile_h($success) ?>
            </div>
        <?php endif; ?>

        <div class="profile-layout">

        <!-- SIDEBAR -->
        <aside class="profile-sidebar">

            <a href="profile.php?tab=profile"
            class="profile-menu <?= $tab === 'profile' ? 'active' : '' ?>">
                <i class="fas fa-user"></i>
                Hồ sơ cá nhân
            </a>

            <a href="profile.php?tab=password"
            class="profile-menu <?= $tab === 'password' ? 'active' : '' ?>">
                <i class="fas fa-lock"></i>
                Đổi mật khẩu
            </a>

            <a href="profile.php?tab=history"
            class="profile-menu <?= $tab === 'history' ? 'active' : '' ?>">
                <i class="fas fa-history"></i>
                Lịch sử thuê
            </a>

            <form action="logout.php" method="POST" style="margin:0;">
                <?php customer_csrf_field(); ?>

                <button type="submit" class="profile-menu profile-menu-logout">
                    <i class="fas fa-sign-out-alt"></i>
                    Đăng xuất
                </button>
            </form>

        </aside>
            <!-- MAIN CONTENT -->
            <main class="profile-content">
                <?php if ($tab === 'history'): ?>

                    <?php include 'rental_history.php'; ?>
                <?php elseif ($tab === 'password'):?>
                    <section class="profile-section" id="change-password">

                    <div class="profile-section-heading">
                        <div>
                            <h2>Bảo mật tài khoản</h2>
                            <p>Thay đổi mật khẩu đăng nhập</p>
                        </div>

                        <i class="fas fa-shield-alt"></i>
                    </div>

                    <form method="POST" class="profile-form">

                        <input type="hidden" name="csrf_token"
                               value="<?= profile_h($_SESSION['profile_csrf']) ?>">

                        <input type="hidden" name="action"
                               value="change_password">

                        <div class="profile-form-grid">

                            <div class="account-form-group profile-full-width">
                                <label>Mật khẩu hiện tại</label>
                                <input type="password" name="current_password"
                                    autocomplete="current-password" required>
                            </div>
                            <div class="account-form-group">
                                
                                <label>Mật khẩu mới</label>

                                <input
                                    type="password"
                                    name="new_password"
                                    id="new_password"
                                    minlength="8"
                                    pattern="(?=.*[A-Z])(?=.*[a-z])(?=.*[0-9])(?=.*[^A-Za-z0-9]).{8,}"
                                    title="Mật khẩu cần ít nhất 8 ký tự, gồm chữ hoa, chữ thường, chữ số và ký tự đặc biệt."
                                    autocomplete="new-password"
                                    required
                                >

                                <details class="password-guide">
                                    <summary>
                                        <i class="fas fa-info-circle"></i>
                                        Xem yêu cầu mật khẩu
                                    </summary>

                                    <div class="password-guide-content">
                                        <p>Mật khẩu cần đáp ứng đầy đủ các điều kiện:</p>
                                        <ul>
                                            <li>Ít nhất 8 ký tự.</li>
                                            <li>Có chữ cái viết hoa (A–Z).</li>
                                            <li>Có chữ cái viết thường (a–z).</li>
                                            <li>Có ít nhất một chữ số (0–9).</li>
                                            <li>Có ít nhất một ký tự đặc biệt (!@#$%^&*).</li>
                                        </ul>
                                    </div>
                                </details>
                            </div>
                            <div class="account-form-group">
                                <label>Xác nhận mật khẩu mới</label>
                                <input type="password" name="confirm_password"
                                    minlength="8" autocomplete="new-password" required>
                            </div>

                        </div>

                        <button type="submit" class="account-submit profile-save">
                            <i class="fas fa-key"></i>
                            Đổi mật khẩu
                        </button>

                    </form>
                </section>
                <?php else: ?>

                <!-- THÔNG TIN CÁ NHÂN -->
                <section class="profile-section" id="personal-info">

                    <div class="profile-section-heading">
                        <div>
                            <h2>Thông tin cá nhân</h2>
                            <p>Quản lý thông tin tài khoản của bạn</p>
                        </div>

                        <i class="fas fa-user-edit"></i>
                    </div>

                    <form method="POST" class="profile-form">

                        <input type="hidden" name="csrf_token"
                               value="<?= profile_h($_SESSION['profile_csrf']) ?>">

                        <input type="hidden" name="action"
                               value="update_profile">

                        <div class="profile-form-grid">

                            <div class="account-form-group">
                                <label>Họ và tên *</label>
                                <input type="text" name="fullname"
                                    value="<?= profile_h($customer['fullname']) ?>"
                                    maxlength="100" required>
                            </div>

                            <div class="account-form-group">
                                <label>Số điện thoại *</label>
                                <input type="tel" name="phone"
                                    value="<?= profile_h($customer['phone']) ?>"
                                    maxlength="11" required>
                            </div>

                            <div class="account-form-group">
                                <label>Email</label>
                                <input type="email" name="email"
                                    value="<?= profile_h($customer['email']) ?>"
                                    maxlength="100">
                            </div>

                            <div class="account-form-group">
                                <label>Số CCCD</label>
                                <input type="text" name="identity_number"
                                    value="<?= profile_h($customer['identity_number']) ?>"
                                    maxlength="20">
                            </div>

                            <div class="account-form-group profile-full-width">
                                <label>Địa chỉ</label>
                                <textarea name="address" rows="3"
                                    maxlength="255"
                                    placeholder="Nhập địa chỉ của bạn"><?= profile_h($customer['address']) ?></textarea>
                            </div>

                        </div>

                        <div class="profile-form-footer">
                            <span>
                                <i class="fas fa-calendar-alt"></i>
                                Thành viên từ:
                                <?= date('d/m/Y', strtotime($customer['created_at'])) ?>
                            </span>

                            <button type="submit" class="account-submit profile-save">
                                <i class="fas fa-save"></i>
                                Lưu thay đổi
                            </button>
                        </div>

                    </form>
                </section>

                <!-- ĐỔI MẬT KHẨU -->
                
<?php endif; ?>
            </main>
        </div>
    </div>
</div>

<script>
// Mở popup
window.openCancelModal = function(modalId) {
    const modal = document.getElementById(modalId);

    if (!modal) {
        console.error('Không tìm thấy popup:', modalId);
        return;
    }

    modal.classList.add('is-open');
    modal.setAttribute('aria-hidden', 'false');
    document.body.style.overflow = 'hidden';
};

// Đóng popup
window.closeCancelModal = function(modalId) {
    const modal = document.getElementById(modalId);

    if (!modal) return;

    modal.classList.remove('is-open');
    modal.setAttribute('aria-hidden', 'true');
    document.body.style.overflow = '';
};

// Hiện ô nhập lý do khác
window.toggleCancelDetail = function(select) {
    const form = select.closest('.cancel-modal-form');
    const detailGroup = form.querySelector('.cancel-detail-group');
    const detailInput = detailGroup.querySelector('textarea');

    const isOther = select.value === 'Lý do khác.';

    detailGroup.hidden = !isOther;
    detailInput.required = isOther;

    if (!isOther) {
        detailInput.value = '';
    }
};

// Đóng popup khi nhấn Escape
document.addEventListener('keydown', function(event) {
    if (event.key === 'Escape') {
        document.querySelectorAll('.cancel-modal.is-open').forEach(modal => {
            window.closeCancelModal(modal.id);
        });
    }
});
</script>
<style>
.profile-menu-logout {
    width: 100%;
    text-align: left;
    cursor: pointer;
    font-family: inherit;
    font-size: inherit;
    border-radius: 8px;

    /* Trạng thái bình thường */
    background: #f1f1f1;
    color: #555;
    border: none;

    transition: all 0.2s ease;
}

/* Khi di chuột */
.profile-menu-logout:hover {
    background: #dc3545;
    color: #fff;
}
</style>
<?php include 'footer.php'; ?>
