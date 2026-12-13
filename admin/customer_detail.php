<?php
$pageTitle = 'Hồ sơ khách hàng';
include 'header.php';

$id = (int)($_GET['id'] ?? 0);
$stmt = $conn->prepare("SELECT * FROM customers WHERE id = ?");
$stmt->bind_param('i', $id);
$stmt->execute();
$customer = $stmt->get_result()->fetch_assoc();

if (!$customer) {
    echo '<div class="alert alert-danger">Không tìm thấy thông tin khách hàng.</div>';
    echo '<a href="customers.php" class="btn btn-light" style="border-radius:10px;"><i class="fas fa-arrow-left me-1"></i> Quay lại danh sách khách hàng</a>';
    include 'footer.php';
    exit;
}

// Lấy toàn bộ lịch sử phiếu thuê của khách hàng
$rStmt = $conn->prepare("
    SELECT r.*,
           GROUP_CONCAT(CONCAT(co.name, ' (x', ri.quantity, ')') SEPARATOR ', ') AS costume_list
    FROM rentals r
    LEFT JOIN rental_items ri ON ri.rental_id = r.id
    LEFT JOIN costumes co ON co.id = ri.costume_id
    WHERE r.customer_id = ?
    GROUP BY r.id
    ORDER BY r.id DESC
");
$rStmt->bind_param('i', $id);
$rStmt->execute();
$rentals = $rStmt->get_result()->fetch_all(MYSQLI_ASSOC);

// Thống kê tổng hợp
$totalOrders = count($rentals);
$completedOrders = 0;
$cancelledOrders = 0;
$totalSpent = 0;

foreach ($rentals as $r) {
    if ($r['status'] === 'cancelled') {
        $cancelledOrders++;
    } else {
        if ($r['status'] === 'returned') $completedOrders++;
        $totalSpent += max(0, (float)$r['rental_amount'] - (float)$r['discount']);
    }
}

$customerNote = trim((string)($customer['note'] ?? ''));
?>

<div class="page-head" style="margin-bottom:20px;">
    <div>
        <h2 style="margin:0 0 4px 0;">Hồ sơ khách hàng: <?= htmlspecialchars($customer['fullname']) ?></h2>
        <p style="margin:0;">Thông tin liên hệ chi tiết và lịch sử thuê trang phục.</p>
    </div>
    <a href="customers.php" class="btn btn-light" style="border-radius:12px;padding:10px 16px;font-weight:600;border:1px solid #e2e0f0;background:#fff;color:#4b2fb6;display:inline-flex;align-items:center;gap:8px;text-decoration:none;">
        <i class="fas fa-arrow-left"></i> Quay lại danh sách
    </a>
</div>

<!-- Khối thông tin chi tiết & Thống kê cân đối -->
<div style="display:grid;grid-template-columns:repeat(auto-fit, minmax(360px, 1fr));gap:18px;margin-bottom:24px;align-items:stretch;">
    <!-- Thẻ Thông tin cá nhân -->
    <div style="background:#fff;border-radius:16px;padding:22px;box-shadow:0 4px 16px rgba(0,0,0,0.04);border:1px solid #f0eef8;display:flex;flex-direction:column;">
        <h4 style="margin:0 0 16px 0;font-size:14px;color:#4b2fb6;text-transform:uppercase;letter-spacing:0.5px;font-weight:700;">Thông tin cá nhân</h4>
        <div style="display:grid;grid-template-columns:1fr 1fr;gap:14px 16px;font-size:14px;">
            <div>
                <span style="color:#888;display:block;font-size:12px;margin-bottom:2px;">Họ và tên</span>
                <strong><?= htmlspecialchars($customer['fullname']) ?></strong>
            </div>
            <div>
                <span style="color:#888;display:block;font-size:12px;margin-bottom:2px;">Số điện thoại</span>
                <strong><?= htmlspecialchars($customer['phone']) ?></strong>
            </div>
            <div>
                <span style="color:#888;display:block;font-size:12px;margin-bottom:2px;">Email</span>
                <strong><?= htmlspecialchars(!empty($customer['email']) ? $customer['email'] : 'Chưa cập nhật') ?></strong>
            </div>
            <div>
                <span style="color:#888;display:block;font-size:12px;margin-bottom:2px;">Số CCCD</span>
                <strong><?= htmlspecialchars(!empty($customer['identity_number']) ? $customer['identity_number'] : 'Chưa cập nhật') ?></strong>
            </div>
            <div style="grid-column:span 2;">
                <span style="color:#888;display:block;font-size:12px;margin-bottom:2px;">Địa chỉ</span>
                <strong><?= htmlspecialchars(!empty($customer['address']) ? $customer['address'] : 'Chưa cập nhật') ?></strong>
            </div>
            <div>
                <span style="color:#888;display:block;font-size:12px;margin-bottom:2px;">Ngày tạo hồ sơ</span>
                <strong><?= date('d/m/Y H:i', strtotime($customer['created_at'])) ?></strong>
            </div>
            <div>
                <span style="color:#888;display:block;font-size:12px;margin-bottom:2px;">Ghi chú</span>
                <strong><?= htmlspecialchars($customerNote !== '' ? $customerNote : 'Không có') ?></strong>
            </div>
        </div>
    </div>

    <!-- Thẻ Thống kê thuê trang phục -->
    <div style="background:#fff;border-radius:16px;padding:22px;box-shadow:0 4px 16px rgba(0,0,0,0.04);border:1px solid #f0eef8;display:flex;flex-direction:column;">
        <h4 style="margin:0 0 16px 0;font-size:14px;color:#4b2fb6;text-transform:uppercase;letter-spacing:0.5px;font-weight:700;">Thống kê thuê trang phục</h4>
        <div style="display:grid;grid-template-columns:1fr 1fr;gap:14px;flex:1;">
            <div style="padding:16px;border-radius:14px;background:#f8f7ff;display:flex;flex-direction:column;justify-content:center;">
                <div style="font-size:13px;color:#666;margin-bottom:4px;">Tổng lượt thuê</div>
                <div style="font-size:22px;font-weight:700;color:#4b2fb6;"><?= $totalOrders ?> phiếu</div>
            </div>
            <div style="padding:16px;border-radius:14px;background:#f4fbf7;display:flex;flex-direction:column;justify-content:center;">
                <div style="font-size:13px;color:#666;margin-bottom:4px;">Đã hoàn tất</div>
                <div style="font-size:22px;font-weight:700;color:#198754;"><?= $completedOrders ?> phiếu</div>
            </div>
            <div style="padding:16px;border-radius:14px;background:#fff5f5;display:flex;flex-direction:column;justify-content:center;">
                <div style="font-size:13px;color:#666;margin-bottom:4px;">Đã hủy</div>
                <div style="font-size:22px;font-weight:700;color:#dc3545;"><?= $cancelledOrders ?> phiếu</div>
            </div>
            <div style="padding:16px;border-radius:14px;background:#fff9eb;display:flex;flex-direction:column;justify-content:center;">
                <div style="font-size:13px;color:#666;margin-bottom:4px;">Tổng tiền thuê</div>
                <div style="font-size:20px;font-weight:700;color:#d97706;"><?= format_price($totalSpent) ?>đ</div>
            </div>
        </div>
    </div>
</div>

<!-- Bảng lịch sử thuê -->
<section class="panel table-panel" style="padding:22px;border-radius:16px;">
    <h4 style="margin:0 0 16px 0;font-size:16px;font-weight:700;">Lịch sử các phiếu thuê (<?= $totalOrders ?>)</h4>

    <?php if (empty($rentals)): ?>
        <div style="text-align:center;padding:32px;color:#888;background:#f9f9fb;border-radius:12px;">
            Khách hàng này chưa có phiếu thuê nào.
        </div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table align-middle">
                <thead>
                    <tr>
                        <th>Mã phiếu</th>
                        <th>Trang phục đã thuê</th>
                        <th>Ngày nhận / trả</th>
                        <th class="text-end">Tiền thuê</th>
                        <th class="text-end">Đã cọc</th>
                        <th class="text-center">Trạng thái</th>
                        <th class="text-end">Thao tác</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($rentals as $r):
                        $code = 'PT' . str_pad((string)$r['id'], 5, '0', STR_PAD_LEFT);
                        $statusText = function_exists('rental_status_label_v2')
                            ? rental_status_label_v2($r['status'])
                            : rental_status_label($r['status']);
                    ?>
                    <tr>
                        <td>
                            <strong style="color:#4b2fb6;"><?= $code ?></strong>
                            <small class="d-block text-muted">Đặt: <?= date('d/m/Y', strtotime($r['created_at'])) ?></small>
                        </td>
                        <td style="max-width:280px;">
                            <?= htmlspecialchars($r['costume_list'] ?: 'Không có dữ liệu') ?>
                        </td>
                        <td style="white-space:nowrap;">
                            Nhận: <strong><?= date('d/m/Y', strtotime($r['receive_date'])) ?></strong>
                            <small class="d-block text-muted">Trả: <?= date('d/m/Y', strtotime($r['return_date'])) ?></small>
                        </td>
                        <td class="text-end" style="font-weight:600;">
                            <?= format_price($r['rental_amount']) ?>đ
                        </td>
                        <td class="text-end">
                            <?= format_price($r['deposit_paid']) ?>đ
                        </td>
                        <td class="text-center">
                            <span class="status status-<?= htmlspecialchars($r['status']) ?>">
                                <?= htmlspecialchars($statusText) ?>
                            </span>
                        </td>
                        <td class="text-end">
                            <a href="rentals.php?view=<?= (int)$r['id'] ?>" class="btn btn-sm btn-light" style="border-radius:8px;border:1px solid #e5e5e5;">
                             Xem phiếu
                              </a>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>

<?php include 'footer.php'; ?>