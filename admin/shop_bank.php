<?php
/**
 * Cấu hình tài khoản ngân hàng Shop (VietQR)
 * Chỉ admin đăng nhập mới truy cập
 */
// Xử lý AJAX test QR (phải ở đầu, trước mọi output)
if (isset($_GET['test']) && $_GET['test'] === '1') {
    header('Content-Type: application/json');
    // Chỉ cần helper, không cần header.php / config.php / session
    require_once 'includes/bank_config.php';
    $addInfo = trim($_GET['addInfo'] ?? '');
    $amount = max(0, (int)($_GET['amount'] ?? 0));
    if ($addInfo === '') {
        echo json_encode(['success' => false, 'message' => 'Thiếu nội dung']);
        exit;
    }
    $qr = build_vietqr_url($addInfo, $amount);
    echo json_encode(['success' => true, 'qr_url' => $qr]);
    exit;
}

require_once 'includes/bank_config.php';
require_once 'header.php';

// Kiểm tra đăng nhập admin
if (empty($_SESSION['admin'])) {
    header('Location: login.php');
    exit;
}

$error = '';
$success = '';
$cfg = get_shop_bank_config();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_bank'])) {
    $input = [
        'bank_code' => $_POST['bank_code'] ?? '',
        'account_number' => $_POST['account_number'] ?? '',
        'account_name' => $_POST['account_name'] ?? '',
    ];
    if (save_shop_bank_config($input)) {
        $cfg = get_shop_bank_config(); // reload
        $success = 'Đã lưu cấu hình ngân hàng thành công.';
        // Log activity
        $adminId = (int)($_SESSION['admin']['id'] ?? 0);
        $ip = $_SERVER['REMOTE_ADDR'] ?? null;
        $desc = 'UPDATE_SHOP_BANK bank_code=' . $cfg['bank_code'] . ' account=' . $cfg['account_number'] . ' name=' . $cfg['account_name'];
        $log = $conn->prepare("INSERT INTO activity_logs(admin_id,action,description,ip_address,created_at) VALUES(?,?,?,?,NOW())");
        if ($log) { $act = 'UPDATE_SHOP_BANK'; $log->bind_param('isss', $adminId, $act, $desc, $ip); @$log->execute(); }
    } else {
        $error = 'Lưu thất bại. Kiểm tra: ngân hàng hợp lệ, số TK chỉ số, tên không rỗng.';
    }
}

// Danh sách ngân hàng VietQR phổ biến
$bankList = [
    'MB' => 'MBBank',
    'VC' => 'Vietcombank',
    'TC' => 'Techcombank',
    'AB' => 'An Binh Bank (ABBank)',
    'VN' => 'VietinBank',
    'BV' => 'Bao Viet Bank',
    'CT' => 'Cao Thai Bank (CBBank)',
    'EB' => 'Eximbank (EIB)',
    'LB' => 'Lien Viet Post Bank',
    'SB' => 'Saigon Bank (SBBank)',
    'VB' => 'VietBank',
    'VP' => 'VPBank',
    'BIDV' => 'BIDV',
    'ICB' => 'BIDV (ICB)',
    'TCB' => 'Techcombank (TCB)',
    'VIB' => 'VIB',
    'ACB' => 'ACB',
    'HDB' => 'HDBank',
    'MSB' => 'MSB',
    'OCB' => 'OCB',
    'SHB' => 'SHB',
    'SSB' => 'SEA Bank',
    'TPB' => 'TPBank',
    'VPB' => 'VPBank (VPB)',
    'VBB' => 'VietBank (VBB)',
    'PGB' => 'PG Bank',
    'LPB' => 'Lien Viet Post Bank (LPB)',
    'BAB' => 'Bac A Bank',
    'KLB' => 'Kien Long Bank',
    'NAB' => 'Nam A Bank',
    'SCB' => 'SCB',
    'SGB' => 'Sacombank',
    'BVB' => 'Bao Viet Bank (BVB)',
    'GPB' => 'GP Bank',
    'KVB' => 'Kien Viet Bank',
    'NVB' => 'National Bank (NVB)',
    'PVCB' => 'PVcomBank',
];
?>
<?php if ($error): ?>
<div class="alert alert-danger"><?= htmlspecialchars($error) ?></div>
<?php endif; ?>
<?php if ($success): ?>
<div class="alert alert-success"><?= htmlspecialchars($success) ?></div>
<?php endif; ?>

<div class="page-head">
    <div>
        <h2>Tài khoản ngân hàng</h2>
        <p></p>
    </div>
</div>

<section class="panel table-panel" style="max-width:720px;">
    <form method="post" class="row g-3" style="padding:24px;">
        <div class="col-md-4">
            <label class="form-label">Ngân hàng <span class="text-danger">*</span></label>
            <select name="bank_code" class="form-select" required>
                <?php foreach ($bankList as $code => $name): ?>
                <option value="<?= $code ?>" <?= $cfg['bank_code'] === $code ? 'selected' : '' ?>><?= $code ?> - <?= $name ?></option>
                <?php endforeach; ?>
            </select>
            <div class="form-text"></div>
        </div>
        <div class="col-md-4">
            <label class="form-label">Số tài khoản <span class="text-danger">*</span></label>
            <input type="text" name="account_number" class="form-control" value="<?= htmlspecialchars($cfg['account_number']) ?>" pattern="\d+" inputmode="numeric" required placeholder="VD: 0123456789">
            <div class="form-text"></div>
        </div>
        <div class="col-md-4">
            <label class="form-label">Tên chủ tài khoản <span class="text-danger">*</span></label>
            <input type="text" name="account_name" class="form-control" value="<?= htmlspecialchars($cfg['account_name']) ?>" required placeholder="VD: LUMIDRESS">
            <div class="form-text"></div>
        </div>
        <div class="col-12">
            <hr>
            <button type="submit" name="save_bank" class="btn-primary-soft"><i class="fas fa-save"></i> Lưu</button>
            <a href="rentals.php" class="btn btn-light ms-2"><i class="fas fa-arrow-left"></i> Quay lại Phiếu thuê</a>
        </div>
    </form>

    <!-- QR Test (tùy chọn) -->
    <div class="row g-3" style="padding:0 24px 24px;">
        <div class="col-12">
            <hr>
            <h6>Kiểm tra QR</h6>
            <div class="row g-3">
                <div class="col-md-4">
                    <label class="form-label">Nội dung test</label>
                    <input type="text" id="test_addinfo" class="form-control" value="TEST_001" placeholder="Nội dung chuyển khoản">
                </div>
                <div class="col-md-4">
                    <label class="form-label">Số tiền (VNĐ)</label>
                    <input type="number" id="test_amount" class="form-control" value="100000" min="0" step="1000">
                </div>
                <div class="col-md-4 d-flex align-items-end">
                    <button type="button" class="btn btn-outline-primary w-100" onclick="genTestQR()"><i class="fas fa-qrcode"></i> Tạo QR test</button>
                </div>
            </div>
            <div class="text-center mt-3" id="test_qr_area" style="display:none;">
                <img id="test_qr_img" src="" alt="QR test" style="max-width:280px;border:1px solid #eee;border-radius:8px;padding:8px;background:#fff;">
            </div>
        </div>
    </div>
</section>

<script>
function genTestQR() {
    const addInfo = document.getElementById('test_addinfo').value.trim();
    const amount = parseInt(document.getElementById('test_amount').value) || 0;
    if (!addInfo) { alert('Nhập nội dung test'); return; }
    // Gọi API build QR (có thể dùng endpoint riêng hoặc build client-side)
    // Ở đây build client-side dựa trên config hiện tại (cần expose config qua JS hoặc AJAX)
    // Tạm dùng fetch về trang này với param test=1
    fetch('shop_bank.php?test=1&addInfo=' + encodeURIComponent(addInfo) + '&amount=' + amount)
        .then(r => r.json())
        .then(d => {
            if (d && d.qr_url) {
                document.getElementById('test_qr_img').src = d.qr_url;
                document.getElementById('test_qr_area').style.display = 'block';
            } else {
                alert('Lỗi: ' + (d?.message || 'Unknown'));
            }
        })
        .catch(() => alert('Lỗi kết nối'));
}
</script>

<?php include 'footer.php'; ?>