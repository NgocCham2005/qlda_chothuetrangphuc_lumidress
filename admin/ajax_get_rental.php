<?php
require_once 'admin_check.php';
$id=(int)($_GET['id']??0);
$stmt=$conn->prepare("SELECT r.*,c.fullname,c.phone,c.email,c.identity_number,c.address, COALESCE((SELECT SUM(ri.unit_price*ri.quantity) FROM rental_items ri WHERE ri.rental_id=r.id),0) AS daily_rate FROM rentals r JOIN customers c ON c.id=r.customer_id WHERE r.id=?");
$stmt->bind_param('i',$id);$stmt->execute();$rental=$stmt->get_result()->fetch_assoc();
if(!$rental){
    if(isset($_GET['html'])){echo '<div class="alert alert-danger">Không tìm thấy phiếu thuê.</div>';}
    else{header('Content-Type: application/json');echo json_encode(['success'=>false,'message'=>'Không tìm thấy phiếu thuê']);}
    exit;
}
$stmt=$conn->prepare("SELECT ri.*,co.id AS code,co.name,co.image,co.color,co.rental_price FROM rental_items ri JOIN costumes co ON co.id=ri.costume_id WHERE ri.rental_id=? ORDER BY ri.id");
$stmt->bind_param('i',$id);$stmt->execute();$items=$stmt->get_result()->fetch_all(MYSQLI_ASSOC);

// Đồng bộ tiền cọc đã thu
$dpStmt=$conn->prepare("SELECT COALESCE(SUM(amount),0) s FROM payments WHERE rental_id=? AND payment_type='deposit' AND status IN ('completed','paid','refunded')");
if($dpStmt){ $dpStmt->bind_param('i',$id); $dpStmt->execute(); $dp=(float)$dpStmt->get_result()->fetch_assoc()['s']; $rental['deposit_paid']=max((float)($rental['deposit_paid']??0),$dp); }

$pst = $conn->prepare("
    SELECT id, amount, payment_type, payment_method, transaction_code, status, paid_at, refunded_at, note
    FROM payments
    WHERE rental_id = ?
    ORDER BY id DESC
");
$pst->bind_param('i', $id);
$pst->execute();
$payments = $pst->get_result()->fetch_all(MYSQLI_ASSOC);

$statusLabel = function_exists('rental_status_label_v2') ? rental_status_label_v2($rental['status']) : rental_status_label($rental['status']);
$lateFee = (float)($rental['late_fee'] ?? 0);
$damageFee = (float)($rental['damage_fee'] ?? 0);
$refundAmt = (float)($rental['refund_amount'] ?? 0);
$extraAmt = (float)($rental['extra_due_amount'] ?? 0);
$depositPaid = (float)($rental['deposit_paid'] ?? 0);
$discount = (float)($rental['discount'] ?? 0);

$netRental = max(0, (float)$rental['rental_amount'] - $discount);
$tongThucTe = $netRental + $lateFee + $damageFee;

$paidStmt = $conn->prepare("
    SELECT COALESCE(SUM(amount), 0) AS paid
    FROM payments
    WHERE rental_id = ?
      AND payment_type IN ('rental', 'extra')
      AND status IN ('completed', 'paid')
");
$paidStmt->bind_param('i', $id);
$paidStmt->execute();
$rentalPaid = (float)$paidStmt->get_result()->fetch_assoc()['paid'];
$soQuyetToan = $tongThucTe - $rentalPaid - $depositPaid;

// Kiểm tra có phải phiếu yêu cầu hủy hoặc đã hủy không
$isPendingCancel = (
    (!empty($rental['cancel_requested_at']) && ($rental['cancel_request_status'] ?? 'pending') === 'pending')
    || (!empty($rental['cancel_requested_at']) && empty($rental['cancel_request_status']))
);
$isCancelFlow = ($isPendingCancel || !empty($rental['cancel_requested_at']) || $rental['status'] === 'cancelled');

$cancelRefundInfo = null;
if ($isCancelFlow) {
    if (function_exists('calculate_cancel_refund')) {
        $cancelRefundInfo = calculate_cancel_refund($rental, $depositPaid);
    } else {
        $receiveDate = date('Y-m-d', strtotime($rental['receive_date'] ?? 'now'));
        $cancelDate = date('Y-m-d', strtotime($rental['cancel_requested_at'] ?? 'now'));
        $daysDiff = max(0, (int)floor((strtotime($receiveDate) - strtotime($cancelDate)) / 86400));
        if ($daysDiff >= 5) {
            $rate = 1.0; $policyText = 'Hủy trước ngày nhận >= 5 ngày (Hoàn 100% cọc)';
        } elseif ($daysDiff > 1) {
            $rate = 0.5; $policyText = 'Hủy trước ngày nhận < 5 ngày (Hoàn 50% cọc)';
        } else {
            $rate = 0.0; $policyText = 'Hủy sát ngày nhận <= 1 ngày (Mất cọc)';
        }
        $cancelRefundInfo = [
            'days_diff' => $daysDiff,
            'percent' => (int)($rate * 100),
            'deposit_paid' => $depositPaid,
            'refund_amount' => round($depositPaid * $rate, -2),
            'policy_text' => $policyText,
        ];
    }
}

if(!isset($_GET['html'])){
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'success' => true,
        'rental' => $rental,
        'items' => $items,
        'payments' => $payments,
        'cancel_refund' => $cancelRefundInfo
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
?>
<div class="rental-detail-grid">
<section>
<div class="detail-title">
    <div>
        <span>Mã phiếu</span>
        <h3>PT<?= str_pad((string)$rental['id'], 5, '0', STR_PAD_LEFT) ?></h3>
    </div>
    <span class="status status-<?= htmlspecialchars($rental['status']) ?>">
        <?= htmlspecialchars($isPendingCancel ? 'Yêu cầu hủy thuê' : $statusLabel) ?>
    </span>
</div>

<div class="detail-items">
<?php foreach($items as $item):?>
<article>
<img src="../uploads/<?= htmlspecialchars($item['image']) ?>" alt="">
<div><strong><?= htmlspecialchars($item['name']) ?></strong><span><?= htmlspecialchars($item['code']) ?> · Size <?= htmlspecialchars($item['selected_size']) ?> · <?= number_format($item['quantity']) ?> bộ</span><small><?= number_format($item['rental_days']) ?> ngày · <?= htmlspecialchars($item['condition_out']) ?></small></div>
<b><?= format_price($item['subtotal']) ?>đ</b>
</article>
<?php endforeach;?>
</div>

<?php if ($isCancelFlow && $cancelRefundInfo !== null):
    $refundMoney = ($rental['status'] === 'cancelled') ? $refundAmt : (float)$cancelRefundInfo['refund_amount'];
    $rentalCode = 'PT' . str_pad((string)$rental['id'], 5, '0', STR_PAD_LEFT);
    $txnCode = 'HOANCOC_' . $rentalCode;
    $qrContent = 'LUMIDRESS|refund|' . $txnCode . '|AMOUNT=' . (int)$refundMoney . '|RENTAL=' . (int)$rental['id'];
    $qrUrl = 'https://api.qrserver.com/v1/create-qr-code/?size=180x180&data=' . urlencode($qrContent);
?>
    <!-- BẢNG TÍNH HOÀN CỌC KHI HỦY THUÊ (KHÔNG HIỆN CÁC KHOẢN THU THÊM/QUYẾT TOÁN TRẢ ĐỒ) -->
    <div class="detail-money">
        <div><span>Tiền thuê (đã hủy, không tính)</span><strong>0đ</strong></div>
        <div><span>Tiền cọc yêu cầu</span><strong><?= format_price($rental['deposit_amount']) ?>đ</strong></div>
        <div><span>Tiền cọc khách đã thanh toán</span><strong class="text-success"><?= format_price($depositPaid) ?>đ</strong></div>
        <div><span>Báo hủy trước ngày nhận</span><strong><?= $cancelRefundInfo['days_diff'] ?> ngày (<?= $cancelRefundInfo['percent'] ?>%)</strong></div>
        <div><span>Chính sách áp dụng</span><strong><?= htmlspecialchars($cancelRefundInfo['policy_text']) ?></strong></div>
        <div class="total">
            <span>Số tiền phải hoàn cọc cho khách</span>
            <strong class="text-danger"><?= format_price($refundMoney) ?>đ</strong>
        </div>
    </div>

    <div class="info-card" style="margin-top:12px;">
        <h4>Thông tin hoàn cọc & QR chuyển khoản</h4>
        <p style="margin:0 0 8px 0;font-size:13px;"><strong>Lý do khách hủy:</strong> <?= htmlspecialchars($rental['cancel_reason'] ?? 'Khách yêu cầu hủy thuê') ?></p>

        <?php if ($refundMoney > 0): ?>
            <div style="display:flex;gap:12px;align-items:center;margin-top:8px;padding:10px;border:1px dashed #d6c7ff;border-radius:10px;background:#faf8ff;">
                <img src="<?= htmlspecialchars($qrUrl) ?>" alt="QR hoàn cọc" width="120" height="120" style="border-radius:8px;background:#fff;padding:4px;border:1px solid #eee;">
                <div style="font-size:13px;color:#444;">
                    <div style="font-weight:600;color:#4b2fb6;margin-bottom:4px;"><i class="fas fa-qrcode"></i> QR hoàn cọc cho khách</div>
                    <div>Khách hàng: <strong><?= htmlspecialchars($rental['fullname']) ?></strong> · <strong><?= htmlspecialchars($rental['phone']) ?></strong></div>
                    <div>Mã TT/nội dung: <strong><?= htmlspecialchars($txnCode) ?></strong></div>
                    <div>Số tiền hoàn cọc: <strong class="text-danger"><?= format_price($refundMoney) ?>đ</strong></div>
                    <div style="color:#777;font-size:12px;margin-top:4px;">Nhân viên quét QR để hoàn cọc, sau đó nhấn nút <strong>"Xác nhận duyệt hủy"</strong> bên phải.</div>
                </div>
            </div>
        <?php else: ?>
            <div style="padding:10px;border-radius:8px;background:#f8f9fa;font-size:13px;color:#555;">
                Số tiền hoàn cọc là <strong>0đ</strong> (hủy &le; 1 ngày mất cọc hoặc khách chưa thanh toán cọc). Nhân viên có thể nhấn <strong>"Xác nhận duyệt hủy"</strong> ngay.
            </div>
        <?php endif; ?>
    </div>

<?php else: ?>
    <!-- BẢNG TÍNH QUYẾT TOÁN CHO PHIẾU THUÊ THÔNG THƯỜNG / TRẢ ĐỒ -->
    <div class="detail-money">
        <div><span>Tiền thuê</span><strong><?= format_price($rental['rental_amount']) ?>đ</strong></div>
        <div><span>Giảm giá</span><strong>-<?= format_price($rental['discount']) ?>đ</strong></div>
        <div><span>Tiền cọc yêu cầu</span><strong><?= format_price($rental['deposit_amount']) ?>đ</strong></div>
        <div><span>Tiền cọc đã thanh toán</span><strong class="text-success"><?= format_price($depositPaid) ?>đ</strong></div>
        <?php if($lateFee>0):?><div><span>Phí trả muộn</span><strong><?= format_price($lateFee) ?>đ</strong></div><?php endif;?>
        <?php if($damageFee>0):?><div><span>Phí hư hỏng</span><strong><?= format_price($damageFee) ?>đ</strong></div><?php endif;?>
        <?php if($extraAmt>0):?><div><span>Cần thu thêm</span><strong class="text-danger"><?= format_price($extraAmt) ?>đ</strong></div><?php endif;?>
        <?php if($refundAmt>0):?><div><span>Hoàn cọc lại</span><strong class="text-success"><?= format_price($refundAmt) ?>đ</strong></div><?php endif;?>
        <div class="total"><span>Tổng chi phí thực tế</span><strong><?= format_price($tongThucTe) ?>đ</strong></div>
        <div><span>So với cọc (quyết toán)</span><strong><?= $soQuyetToan>0?'+':'' ?><?= format_price($soQuyetToan) ?>đ</strong></div>
        <?php if($soQuyetToan>0): ?><div><span>Kịch bản A (THU_THEM)</span><strong class="text-danger">Cần thu thêm <?= format_price($extraAmt>0?$extraAmt:$soQuyetToan) ?>đ</strong></div><?php elseif($soQuyetToan<0): ?><div><span>Kịch bản B (HOAN_COC)</span><strong class="text-success">Cọc thừa <?= format_price($refundAmt>0?$refundAmt:abs($soQuyetToan)) ?>đ</strong></div><?php endif; ?>
        <div><span>Đã thanh toán</span><strong><?= format_price($rental['paid_amount']) ?>đ</strong></div>
    </div>
<?php endif; ?>

<?php if(!empty($payments)): ?>
<div class="info-card" style="margin-top:12px;"><h4>Lịch sử thanh toán / cọc</h4>
<?php foreach($payments as $p):
  $m = $p['payment_method'] ?? '';
  $t=$p['transaction_code'] ?? '';
  $pl=function_exists('payment_type_label')?payment_type_label($p['payment_type']):$p['payment_type'];
  $isBank=in_array(strtolower((string)$m),['bank','transfer','chuyenkhoan','chuyen_khoan'],true);
  $qrUrl='';
  $isExtraPending = ($p['payment_type']==='extra' && in_array(($p['status'] ?? ''),['pending',''],true));
  if($t!=='' && ($isBank || $isExtraPending)){
    $qrContent='LUMIDRESS|'.$p['payment_type'].'|'.$t.'|AMOUNT='.(int)$p['amount'].'|RENTAL='.(int)$rental['id'];
    $qrUrl='https://api.qrserver.com/v1/create-qr-code/?size=180x180&data='.urlencode($qrContent);
  }
  $tag=''; if($p['payment_type']==='extra') $tag='THU_THEM'; elseif($p['payment_type']==='refund') $tag='HOAN_COC';
?>
  <div style="margin:8px 0;padding:10px;border:1px solid #eee;border-radius:10px;background:#fff;">
    <p style="margin:0 0 4px 0;font-size:13px;"><strong><?= htmlspecialchars($pl) ?></strong><?php if($tag): ?> <span style="color:#888;">(<?= $tag ?>)</span><?php endif; ?> · <?= format_price($p['amount']) ?>đ · <?= htmlspecialchars($m?:'N/A') ?><?php if($t): ?> · <span style="color:#5b4bdb;">Mã TT: <?= htmlspecialchars($t) ?></span><?php endif; ?><?php if(!empty($p['status'])): ?> · <em><?= htmlspecialchars($p['status']) ?></em><?php endif; ?></p>
    <?php if(!empty($p['note'])): ?><p style="margin:0;font-size:12px;color:#666;"><?= htmlspecialchars($p['note']) ?></p><?php endif; ?>
    <?php if($qrUrl): ?>
      <div style="display:flex;gap:12px;align-items:center;margin-top:10px;padding:10px;border:1px dashed #d6c7ff;border-radius:10px;background:#faf8ff;">
        <img src="<?= htmlspecialchars($qrUrl) ?>" alt="QR thanh toán" width="120" height="120" style="border-radius:8px;background:#fff;padding:4px;border:1px solid #eee;">
        <div style="font-size:13px;color:#444;">
          <div style="font-weight:600;color:#4b2fb6;margin-bottom:4px;"><i class="fas fa-qrcode"></i> <?= $p['payment_type']==='extra'?'QR thu thêm (động)':'Chuyển khoản' ?></div>
          <div>Mã TT/nội dung: <strong><?= htmlspecialchars($t) ?></strong></div>
          <div>Số tiền: <strong><?= format_price($p['amount']) ?>đ</strong></div>
          <div style="color:#777;font-size:12px;margin-top:4px;">Quét QR để thanh toán/đối soát giao dịch chuyển khoản.</div>
        </div>
      </div>
    <?php endif; ?>
  </div>
<?php endforeach; ?>
</div>
<?php endif; ?>
</section>

<aside>
<div class="info-card"><h4>Khách hàng</h4><p><strong><?= htmlspecialchars($rental['fullname']) ?></strong></p><p><i class="fas fa-phone"></i><?= htmlspecialchars($rental['phone']) ?></p><p><i class="fas fa-envelope"></i><?= htmlspecialchars($rental['email']?:'Chưa có email') ?></p><p><i class="fas fa-id-card"></i><?= htmlspecialchars($rental['identity_number']?:'Chưa có CCCD') ?></p><p><i class="fas fa-location-dot"></i><?= htmlspecialchars($rental['address']?:'Chưa có địa chỉ') ?></p></div>
<div class="info-card"><h4>Thời gian thuê</h4>
    <p><i class="fas fa-calendar-plus"></i>Ngày đặt: <?= date('d/m/Y H:i',strtotime($rental['created_at'])) ?></p>
    <?php if(!empty($rental['cancel_requested_at'])):?><p><i class="fas fa-ban"></i>Ngày yêu cầu hủy: <?= date('d/m/Y H:i',strtotime($rental['cancel_requested_at'])) ?></p><?php endif;?>
    <p><i class="fas fa-calendar-check"></i>Nhận dự kiến: <?= date('d/m/Y',strtotime($rental['receive_date'])) ?></p>
    <p><i class="fas fa-calendar-xmark"></i>Trả dự kiến: <?= date('d/m/Y',strtotime($rental['return_date'])) ?></p>
    <?php if(!empty($rental['actual_return_at'])):?><p><i class="fas fa-clock"></i>Trả thực tế: <?= date('d/m/Y H:i',strtotime($rental['actual_return_at'])) ?></p><?php endif;?>
    <p><i class="fas fa-wallet"></i><?= payment_status_label($rental['payment_status']) ?></p>
</div>
<?php if($rental['note']):?><div class="info-card"><h4>Ghi chú</h4><p><?= nl2br(htmlspecialchars($rental['note'])) ?></p></div><?php endif;?>

<?php if ($isPendingCancel): ?>
    <div id="cancelActionButtons" style="display:flex;flex-direction:column;gap:8px;">
        <button type="button"
                class="detail-print"
                style="border:none;cursor:pointer;width:100%;"
                onclick="document.getElementById('cancelActionButtons').style.display='none'; document.getElementById('inlineApproveBox').style.display='block';">
            <i class="fas fa-check-circle"></i>Xác nhận duyệt hủy
        </button>
        <button type="button"
                class="btn btn-light"
                style="width:100%;border-radius:12px;padding:10px;cursor:pointer;"
                onclick="document.getElementById('cancelActionButtons').style.display='none'; document.getElementById('inlineRejectBox').style.display='block';">
            <i class="fas fa-times"></i> Từ chối yêu cầu hủy
        </button>
    </div>

    <!-- Khung xác nhận DUYỆT HỦY hiện trực tiếp -->
    <form id="inlineApproveBox" method="POST" action="rentals.php" style="display:none;padding:14px;border:1px solid #d6c7ff;border-radius:12px;background:#faf8ff;">
        <input type="hidden" name="rental_id" value="<?= (int)$rental['id'] ?>">
        <input type="hidden" name="cancel_request_action" value="approve">
        <div style="font-weight:700;color:#4b2fb6;margin-bottom:6px;font-size:14px;">
            Xác nhận duyệt hủy phiếu PT<?= str_pad((string)$rental['id'], 5, '0', STR_PAD_LEFT) ?>?
        </div>
        <p style="font-size:13px;color:#444;margin-bottom:12px;line-height:1.5;">
            Xác nhận đã hoàn cọc <strong class="text-danger"><?= format_price($refundMoney) ?>đ</strong> cho khách và chuyển phiếu sang trạng thái <strong>Đã hủy</strong>.
        </p>
        <div style="display:flex;gap:8px;">
            <button type="button" class="btn btn-light" style="flex:1;border-radius:10px;"
                    onclick="document.getElementById('inlineApproveBox').style.display='none'; document.getElementById('cancelActionButtons').style.display='flex';">
                Quay lại
            </button>
            <button type="submit" class="btn btn-success" style="flex:1;border-radius:10px;font-weight:600;">
                Đồng ý duyệt
            </button>
        </div>
    </form>

    <!-- Khung xác nhận TỪ CHỐI HỦY hiện trực tiếp -->
    <form id="inlineRejectBox" method="POST" action="rentals.php" style="display:none;padding:14px;border:1px solid #f5c2c7;border-radius:12px;background:#fff5f5;">
        <input type="hidden" name="rental_id" value="<?= (int)$rental['id'] ?>">
        <input type="hidden" name="cancel_request_action" value="reject">
        <div style="font-weight:700;color:#b02a37;margin-bottom:6px;font-size:14px;">
            Từ chối yêu cầu hủy phiếu PT<?= str_pad((string)$rental['id'], 5, '0', STR_PAD_LEFT) ?>?
        </div>
        <p style="font-size:13px;color:#444;margin-bottom:12px;line-height:1.5;">
            Phiếu thuê sẽ được giữ nguyên hiệu lực như ban đầu.
        </p>
        <div style="display:flex;gap:8px;">
            <button type="button" class="btn btn-light" style="flex:1;border-radius:10px;"
                    onclick="document.getElementById('inlineRejectBox').style.display='none'; document.getElementById('cancelActionButtons').style.display='flex';">
                Quay lại
            </button>
            <button type="submit" class="btn btn-danger" style="flex:1;border-radius:10px;font-weight:600;">
                Đồng ý từ chối
            </button>
        </div>
    </form>
<?php elseif (!$isCancelFlow): ?>
    <a class="detail-print" target="_blank" href="print_rental.php?id=<?= $rental['id'] ?>"><i class="fas fa-print"></i>In phiếu thuê</a>
<?php endif; ?>
</aside>
</div>