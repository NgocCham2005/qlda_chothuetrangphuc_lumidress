<?php
require_once '../customer_auth.php';
require_once '../includes/bank_config.php';
if (!customer_logged_in()) { header('Location: login.php'); exit; }
$customerId = (int)($_SESSION['customer_id'] ?? 0);
$error=''; $success=false; $rentalId=0; $rentalCode=''; $depositTxn=''; $depositAmount=0;

if($_SERVER['REQUEST_METHOD']==='POST' && isset($_POST['confirm_deposit'])){
  try{
    $rentalId=(int)($_POST['rental_id'] ?? 0);
    $depositTxn=trim($_POST['deposit_txn'] ?? '');
    if($rentalId<=0) throw new Exception('Phiếu thuê không hợp lệ');
    $conn->begin_transaction();
    $stmt=$conn->prepare("SELECT
    id,
    customer_id,
    status,
    deposit_amount,
    receive_date,
    return_date,
    rental_amount,
    final_amount,
    payment_deadline
FROM rentals
WHERE id = ?
FOR UPDATE");
    if(!$stmt) throw new Exception('Lỗi truy vấn: '.$conn->error);
    $stmt->bind_param('i',$rentalId);$stmt->execute();$r=$stmt->get_result()->fetch_assoc();
    if(!$r) throw new Exception('Không tìm thấy phiếu thuê');
    if((int)$r['customer_id'] !== $customerId) throw new Exception('Bạn không có quyền xác nhận phiếu này');
    if(in_array($r['status'],['cancelled','completed'],true)) throw new Exception('Phiếu thuê không ở trạng thái chờ cọc');
    // nếu đã cọc rồi thì coi như thành công
if(in_array($r['status'],['deposited','confirmed','picked_up','returned','overdue'],true)){
    $conn->commit();

    $success = true;
    $rentalCode = 'PT'.str_pad((string)$rentalId,5,'0',STR_PAD_LEFT);
    $depositAmount = (float)$r['deposit_amount'];

    unset($_SESSION['pending_rental']);
    $_SESSION['cart'] = [];
}
    else {
// Kiểm tra thời hạn thanh toán dựa trên database
$deadline = strtotime($r['payment_deadline'] ?? '');

if (!$deadline || time() > $deadline) {
    $cancel = $conn->prepare("
        UPDATE rentals
        SET status = 'cancelled',
            payment_status = 'unpaid',
            updated_at = NOW()
        WHERE id = ?
          AND status = 'pending'
    ");
    $cancel->bind_param('i', $rentalId);
    $cancel->execute();

    $cancelPayment = $conn->prepare("
        UPDATE payments
        SET status = 'expired'
        WHERE rental_id = ?
          AND payment_type = 'deposit'
          AND status = 'pending'
    ");
    $cancelPayment->bind_param('i', $rentalId);
    $cancelPayment->execute();

    $conn->commit();
    unset($_SESSION['pending_rental']);

    throw new Exception('Phiếu đã hết thời gian chờ thanh toán 15 phút. Vui lòng tạo lại.');
}

// Lấy giao dịch cọc đang chờ thanh toán
$pst = $conn->prepare("
    SELECT id, amount, transaction_code
    FROM payments
    WHERE rental_id = ?
      AND payment_type = 'deposit'
      AND status = 'pending'
    ORDER BY id DESC
    LIMIT 1
    FOR UPDATE
");

$pst->bind_param('i', $rentalId);
$pst->execute();
$payment = $pst->get_result()->fetch_assoc();

if (!$payment) {
    throw new Exception('Không tìm thấy giao dịch đặt cọc đang chờ thanh toán.');
}

$depositAmount = (float)$payment['amount'];
$storedTxn = (string)$payment['transaction_code'];

// Đối chiếu mã giao dịch
if ($depositTxn === '' || !hash_equals($storedTxn, $depositTxn)) {
    throw new Exception('Mã giao dịch không hợp lệ.');
}

// Kiểm tra lại lịch trống trước khi khóa
$itq = $conn->prepare("
    SELECT costume_id, quantity
    FROM rental_items
    WHERE rental_id = ?
");
$itq->bind_param('i', $rentalId);
$itq->execute();
$items = $itq->get_result()->fetch_all(MYSQLI_ASSOC);

foreach ($items as $it) {
    $avail = available_quantity(
        $conn,
        (int)$it['costume_id'],
        $r['receive_date'],
        $r['return_date'],
        $rentalId
    );

    if ($avail < (int)$it['quantity']) {
        throw new Exception('Một số trang phục đã hết chỗ trong thời gian này, không thể xác nhận cọc.');
    }
}

// Cập nhật trạng thái phiếu thuê
$updateRental = $conn->prepare("
    UPDATE rentals
    SET status = 'deposited',
        payment_status = 'partial',
        deposit_paid = ?,
        deposit_paid_at = NOW(),
        cancel_deadline = DATE_ADD(NOW(), INTERVAL 30 MINUTE),
        cancel_request_status = NULL,
        updated_at = NOW()
    WHERE id = ?
      AND status IN ('pending', 'reserved')
");

$updateRental->bind_param('di', $depositAmount, $rentalId);
$updateRental->execute();

if ($updateRental->affected_rows !== 1) {
    throw new Exception('Không thể xác nhận phiếu thuê hoặc trạng thái phiếu đã thay đổi.');
}

// Cập nhật giao dịch cọc cũ, không tạo bản ghi mới
$updatePayment = $conn->prepare("
    UPDATE payments
    SET status = 'completed',
        paid_at = NOW()
    WHERE id = ?
      AND status = 'pending'
");

$updatePayment->bind_param('i', $payment['id']);
$updatePayment->execute();

if ($updatePayment->affected_rows !== 1) {
    throw new Exception('Không thể cập nhật giao dịch đặt cọc.');
}

if (function_exists('sync_rental_payment')) {
    sync_rental_payment($conn, $rentalId);
}

if (function_exists('sync_rental_deposit_paid')) {
    @sync_rental_deposit_paid($conn, $rentalId);
}
      $conn->commit();
      $success=true; $rentalCode='PT'.str_pad((string)$rentalId,5,'0',STR_PAD_LEFT);
      unset($_SESSION['pending_rental']); $_SESSION['cart']=[];
    }
  }catch(Throwable $e){ @$conn->rollback(); $error=$e->getMessage(); }
} elseif($_SERVER['REQUEST_METHOD']==='POST' && isset($_POST['pay_deposit'])){
  // tương thích luồng cũ (nếu còn)
  $error='Luồng thanh toán đã được cập nhật. Vui lòng quay lại giỏ/chi tiết đơn để tạo phiếu chờ cọc và xác nhận.';
} else {
  $error='Yêu cầu không hợp lệ.';
}

$pageTitle='Kết quả thanh toán cọc – Lumi Dress';
include 'header.php';
?>
<section class="section"><div class="container">
  <?php if($success): ?>
    <?php $qrContent=$depositTxn!==''?$depositTxn:('PT'.str_pad((string)$rentalId,5,'0',STR_PAD_LEFT)); $qrUrl='https://api.qrserver.com/v1/create-qr-code/?size=180x180&data='.urlencode($qrContent); ?>
    <div class="empty-state" style="padding:40px 0;">
      <i class="fas fa-circle-check" style="color:#2e7d32;"></i>
      <h3>Đã xác nhận cọc & khóa lịch</h3>
      <p>Phiếu thuê <strong><?= htmlspecialchars($rentalCode) ?></strong> đã chuyển sang trạng thái <strong>Đã cọc</strong>. Lịch thuê đã được khóa.</p>
      <p>Nội dung/Mã thanh toán cọc: <strong style="color:#4b2fb6;word-break:break-all;"><?= htmlspecialchars($depositTxn!==''?$depositTxn:$rentalCode) ?></strong></p>
      <?php if($depositAmount>0): ?><p>Số tiền cọc: <strong><?= format_price($depositAmount) ?>đ</strong></p><?php endif; ?>
      <div style="margin:12px 0;"><img src="<?= htmlspecialchars($qrUrl) ?>" alt="QR mã cọc" width="180" height="180" style="border-radius:8px;background:#fff;padding:6px;"></div>
      <p><a href="rental_detail.php?id=<?= (int)$rentalId ?>" style="color:var(--primary)">Xem phiếu thuê của tôi</a> · <a href="products.php" style="color:var(--primary)">Tiếp tục xem trang phục</a></p>
    </div>
  <?php else: ?>
    <div class="alert alert-danger"><?= htmlspecialchars($error?:'Không thể xử lý thanh toán.') ?></div>
    <p><a href="checkout.php">Quay lại chi tiết đơn</a> · <a href="cart.php">Giỏ thuê</a></p>
  <?php endif; ?>
</div></section>
<?php include 'footer.php'; ?>
