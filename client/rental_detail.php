
<?php
require_once '../customer_auth.php';
require_customer_login();

$customerId = (int)$_SESSION['customer_id'];
$rentalId = (int)($_GET['id'] ?? 0);
$error = '';
$cancelReasonError = '';

$isAjax = isset($_GET['ajax']) && $_GET['ajax'] === '1';
$reviewSuccess = isset($_GET['review']) && $_GET['review'] === 'success';

if ($rentalId <= 0) {
    die('Phiếu thuê không hợp lệ.');
}

// Lấy phiếu thuê của khách hàng
$stmt = $conn->prepare("
    SELECT *
    FROM rentals
    WHERE id = ?
      AND customer_id = ?
    LIMIT 1
");

$stmt->bind_param('ii', $rentalId, $customerId);
$stmt->execute();

$rental = $stmt->get_result()->fetch_assoc();

if (!$rental) {
    die('Không tìm thấy phiếu thuê.');
}


// =====================================================
// XỬ LÝ YÊU CẦU HỦY PHIẾU THUÊ
// =====================================================

if (
    $_SERVER['REQUEST_METHOD'] === 'POST'
    && ($_POST['action'] ?? '') === 'request_cancel'
) {
    if (!verify_customer_csrf()) {
        die('Yêu cầu không hợp lệ.');
    }

    $reason = trim($_POST['cancel_reason'] ?? '');

    if ($reason === '') {
        $cancelReasonError = 'Vui lòng nhập lý do hủy thuê.';
    } elseif (mb_strlen($reason) < 5) {
        $cancelReasonError = 'Lý do hủy phải có ít nhất 5 ký tự, không tính khoảng trắng.';
    } elseif (mb_strlen($reason) > 500) {
        $cancelReasonError = 'Lý do hủy không được vượt quá 500 ký tự.';
    } else {
        try {
            $conn->begin_transaction();

            $stmt = $conn->prepare("
                SELECT id, status, cancel_deadline, cancel_request_status
                FROM rentals
                WHERE id = ?
                  AND customer_id = ?
                FOR UPDATE
            ");

            $stmt->bind_param('ii', $rentalId, $customerId);
            $stmt->execute();

            $current = $stmt->get_result()->fetch_assoc();

            if (!$current) {
                throw new Exception('Không tìm thấy phiếu thuê.');
            }

            if ($current['status'] !== 'deposited') {
                throw new Exception('Phiếu thuê không đủ điều kiện hủy.');
            }

            if (!empty($current['cancel_request_status'])) {
                throw new Exception('Phiếu thuê đã có yêu cầu hủy.');
            }

                if (
                    empty($current['cancel_deadline']) ||
                    strtotime($current['cancel_deadline']) < time()
                ) {
                    throw new Exception('Đã hết thời hạn hủy thuê 30 phút.');
                }

            $stmt = $conn->prepare("
                UPDATE rentals
                SET cancel_request_status = 'pending',
                    cancel_requested_at = NOW(),
                    cancel_reason = ?,
                    cancel_processed_at = NULL,
                    updated_at = NOW()
                WHERE id = ?
                AND customer_id = ?
                AND cancel_request_status IS NULL
            ");

            $stmt->bind_param(
                'sii',
                $reason,
                $rentalId,
                $customerId
            );

            $stmt->execute();

            if ($stmt->affected_rows !== 1) {
                throw new Exception('Không thể gửi yêu cầu hủy.');
            }

            $conn->commit();

            if ($isAjax) {
                $_GET['cancel'] = 'success';

                // Cập nhật lại dữ liệu phiếu thuê
                $stmt = $conn->prepare("
                    SELECT *
                    FROM rentals
                    WHERE id = ?
                    AND customer_id = ?
                    LIMIT 1
                ");

                $stmt->bind_param('ii', $rentalId, $customerId);
                $stmt->execute();

                $rental = $stmt->get_result()->fetch_assoc();

            } else {
                header('Location: rental_detail.php?id=' . $rentalId . '&cancel=success');
                exit;
            }

        } catch (Throwable $e) {
            $conn->rollback();
            $error = $e->getMessage();
        }
    }
}


// =====================================================
// XỬ LÝ ĐÁNH GIÁ TRANG PHỤC
// =====================================================

if (
    $_SERVER['REQUEST_METHOD'] === 'POST'
    && ($_POST['action'] ?? '') === 'submit_review'
) {
    if (!verify_customer_csrf()) {
        die('Yêu cầu không hợp lệ.');
    }

    $itemId = (int)($_POST['rental_item_id'] ?? 0);
    $rating = (int)($_POST['rating'] ?? 0);
    $comment = trim($_POST['comment'] ?? '');

    if ($itemId <= 0) {
        $error = 'Trang phục không hợp lệ.';
    } elseif ($rating < 1 || $rating > 5) {
        $error = 'Vui lòng chọn số sao từ 1 đến 5 trước khi gửi đánh giá.';
    } elseif (mb_strlen($comment) > 500) {
        $error = 'Nội dung đánh giá tối đa 500 ký tự.';
    } else {
        try {
            $conn->begin_transaction();

            $stmt = $conn->prepare("
                SELECT id, status
                FROM rentals
                WHERE id = ?
                  AND customer_id = ?
                FOR UPDATE
            ");

            $stmt->bind_param('ii', $rentalId, $customerId);
            $stmt->execute();

            $currentRental = $stmt->get_result()->fetch_assoc();

            if (!$currentRental) {
                throw new Exception('Không tìm thấy phiếu thuê.');
            }

            if ($currentRental['status'] !== 'returned') {
                throw new Exception(
                    'Bạn chỉ có thể đánh giá khi phiếu thuê đã được trả.'
                );
            }

            $stmt = $conn->prepare("
                SELECT id, costume_id
                FROM rental_items
                WHERE id = ?
                  AND rental_id = ?
                LIMIT 1
            ");

            $stmt->bind_param('ii', $itemId, $rentalId);
            $stmt->execute();

            $item = $stmt->get_result()->fetch_assoc();

            if (!$item) {
                throw new Exception('Trang phục không thuộc phiếu thuê này.');
            }

            $check = $conn->prepare("
                SELECT id
                FROM reviews
                WHERE rental_item_id = ?
                  AND customer_id = ?
                LIMIT 1
            ");

            $check->bind_param('ii', $itemId, $customerId);
            $check->execute();

            if ($check->get_result()->num_rows > 0) {
                throw new Exception('Bạn đã đánh giá trang phục này rồi.');
            }

            $costumeId = (int)$item['costume_id'];

            $stmt = $conn->prepare("
                INSERT INTO reviews (
                    rental_id,
                    rental_item_id,
                    customer_id,
                    costume_id,
                    rating,
                    comment,
                    status,
                    created_at
                )
                VALUES (?, ?, ?, ?, ?, ?, 1, NOW())
            ");

            $stmt->bind_param(
                'iiiiis',
                $rentalId,
                $itemId,
                $customerId,
                $costumeId,
                $rating,
                $comment
            );

            if (!$stmt->execute()) {
                throw new Exception('Không thể lưu đánh giá.');
            }

            $conn->commit();

            $reviewSuccess = true;

            // Nếu không phải AJAX thì vẫn chuyển hướng như cách cũ
            if (!$isAjax) {
                header('Location: rental_detail.php?id=' . $rentalId . '&review=success');
                exit;
            }

        } catch (Throwable $e) {
            $conn->rollback();
            $error = $e->getMessage();
        }
    }
}


// =====================================================
// LẤY DANH SÁCH TRANG PHỤC
// =====================================================

$stmt = $conn->prepare("
    SELECT ri.*, c.name, c.image
    FROM rental_items ri
    LEFT JOIN costumes c ON c.id = ri.costume_id
    WHERE ri.rental_id = ?
    ORDER BY ri.id
");

$stmt->bind_param('i', $rentalId);
$stmt->execute();

$items = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);


// =====================================================
// LẤY LỊCH SỬ THANH TOÁN
// =====================================================

$stmt = $conn->prepare("
    SELECT *
    FROM payments
    WHERE rental_id = ?
    ORDER BY id ASC
");

$stmt->bind_param('i', $rentalId);
$stmt->execute();

$payments = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);


// =====================================================
// HÀM HIỂN THỊ TRẠNG THÁI
// =====================================================

function detail_status($status) {
    $labels = [
        'pending' => 'Chờ xác nhận',
        'deposited' => 'Đã xác nhận',
        'reserved' => 'Đã xác nhận',
        'confirmed' => 'Đã xác nhận',
        'picked_up' => 'Đang thuê',
        'overdue' => 'Quá hạn trả',
        'returned' => 'Đã hoàn trả',
        'completed' => 'Hoàn tất',
        'cancelled' => 'Đã hủy'
    ];

    return $labels[$status] ?? $status;
}

if (!$isAjax) {
    include 'header.php';
}
?>

<style>
/* =========================================
   GIAO DIỆN CHI TIẾT PHIẾU THUÊ - TONE TÍM
========================================= */

#rental-detail-content {
    color: #514064 !important;
    font-size: 15px !important;
}

#rental-detail-content .container {
    max-width: 1100px !important;
}

#rental-detail-content h2 {
    color: #7046a5 !important;
    font-size: 30px !important;
    font-weight: 800 !important;
    margin-bottom: 25px !important;
    padding-bottom: 14px !important;
    border-bottom: 3px solid #c8a9e8 !important;
}

#rental-detail-content h4 {
    color: #7046a5 !important;
    font-size: 23px !important;
    font-weight: 800 !important;
    margin-bottom: 20px !important;
}

#rental-detail-content h5 {
    display: block !important;
    color: #7046a5 !important;
    font-size: 20px !important;
    font-weight: 800 !important;
    margin: 25px 0 18px !important;
    padding: 13px 16px !important;
    background: #f3ecfb !important;
    border-left: 5px solid #9665c7 !important;
    border-radius: 7px !important;
}

#rental-detail-content .container > div[style*="background:#fff"] {
    border: 1px solid #e5d8f1 !important;
    border-radius: 15px !important;
    box-shadow: 0 5px 20px rgba(112, 70, 165, .10) !important;
}

#rental-detail-content hr {
    border: 0 !important;
    border-top: 1px solid #e8ddf2 !important;
    margin: 25px 0 !important;
}

/* =========================================
   KHU VỰC ĐÁNH GIÁ
========================================= */

#rental-detail-content .review-section {
    display: block !important;
    margin-top: 22px !important;
    padding: 23px !important;
    background: #f8f3ff !important;
    border: 1px solid #dfcef1 !important;
    border-radius: 14px !important;
    box-shadow: 0 4px 14px rgba(112, 70, 165, .09) !important;
}

#rental-detail-content .review-heading {
    display: flex !important;
    align-items: center !important;
    gap: 10px !important;
    margin-bottom: 17px !important;
    padding-bottom: 13px !important;
    border-bottom: 1px solid #e3d5f1 !important;
    color: #7046a5 !important;
    font-size: 21px !important;
    font-weight: 800 !important;
}

#rental-detail-content .review-heading i {
    color: #e6a52e !important;
    font-size: 23px !important;
}

#rental-detail-content .review-product-name {
    display: inline-block !important;
    padding: 8px 13px !important;
    background: #eadcf8 !important;
    border-radius: 8px !important;
    color: #7046a5 !important;
    font-size: 16px !important;
    font-weight: 800 !important;
}

#rental-detail-content .review-form {
    display: flex !important;
    flex-direction: column !important;
    gap: 16px !important;
    margin-top: 18px !important;
}

#rental-detail-content .review-form-group {
    display: flex !important;
    flex-direction: column !important;
    gap: 8px !important;
}

#rental-detail-content .review-form-group label {
    color: #60447d !important;
    font-size: 15px !important;
    font-weight: 700 !important;
}

#rental-detail-content .review-rating-error {
    margin: 0 !important;
    color: #bd4655 !important;
    font-size: 13px !important;
}

#rental-detail-content .review-form select,
#rental-detail-content .review-form textarea {
    display: block !important;
    width: 100% !important;
    padding: 12px 14px !important;
    border: 1px solid #d9c7ed !important;
    border-radius: 9px !important;
    background: #fff !important;
    color: #514064 !important;
    font-size: 14px !important;
    box-shadow: none !important;
    outline: none !important;
}

#rental-detail-content .review-form select:focus,
#rental-detail-content .review-form textarea:focus {
    border-color: #9665c7 !important;
    box-shadow: 0 0 0 3px rgba(150, 101, 199, .15) !important;
}

#rental-detail-content .review-form textarea {
    min-height: 110px !important;
    resize: vertical !important;
}

#rental-detail-content .review-form textarea::placeholder {
    color: #b3a5c2 !important;
}

#rental-detail-content .review-submit {
    display: inline-flex !important;
    align-items: center !important;
    justify-content: center !important;
    align-self: flex-start !important;
    gap: 8px !important;
    padding: 12px 25px !important;
    border: none !important;
    border-radius: 9px !important;
    background: linear-gradient(135deg, #a477d0, #7546a8) !important;
    color: #fff !important;
    font-size: 15px !important;
    font-weight: 700 !important;
    cursor: pointer !important;
    box-shadow: 0 4px 12px rgba(117, 70, 168, .25) !important;
    transition: all .25s ease !important;
}

#rental-detail-content .review-submit:hover {
    background: linear-gradient(135deg, #8958bd, #60358f) !important;
    color: #fff !important;
    transform: translateY(-2px) !important;
    box-shadow: 0 6px 15px rgba(117, 70, 168, .3) !important;
}

#rental-detail-content .review-submit i {
    color: #fff !important;
}

#rental-detail-content .review-submit:disabled {
    opacity: .7 !important;
    cursor: wait !important;
    transform: none !important;
}

#rental-detail-content .review-existing {
    padding: 18px !important;
    margin-top: 15px !important;
    background: #fff !important;
    border: 1px solid #e5d8f1 !important;
    border-radius: 11px !important;
}

#rental-detail-content .review-existing-title {
    color: #5c936b !important;
    font-size: 15px !important;
    font-weight: 800 !important;
}

#rental-detail-content .review-stars {
    margin: 10px 0 !important;
    color: #e5a52e !important;
    font-size: 25px !important;
    letter-spacing: 3px !important;
}

#rental-detail-content .review-comment {
    padding: 12px 14px !important;
    margin: 10px 0 !important;
    background: #f8f4fc !important;
    border-left: 3px solid #a477d0 !important;
    border-radius: 6px !important;
    color: #554b63 !important;
    font-size: 14px !important;
    line-height: 1.7 !important;
    overflow-wrap: anywhere !important;
}

#rental-detail-content .review-date {
    color: #a091ae !important;
    font-size: 12px !important;
}

#rental-detail-content .review-notice {
    display: flex !important;
    gap: 10px !important;
    padding: 14px 16px !important;
    margin-top: 18px !important;
    background: #f4effa !important;
    border: 1px solid #e2d5ef !important;
    border-radius: 9px !important;
    color: #78658c !important;
    font-size: 14px !important;
    line-height: 1.6 !important;
}

#rental-detail-content .review-notice i {
    color: #9665c7 !important;
}

/* =========================================
   YÊU CẦU HỦY PHIẾU THUÊ
========================================= */

#rental-detail-content .cancel-submit {
    display: inline-flex !important;
    align-items: center !important;
    justify-content: center !important;
    gap: 8px !important;
    margin-top: 12px !important;
    padding: 12px 23px !important;
    border: none !important;
    border-radius: 9px !important;
    background: linear-gradient(135deg, #a477d0, #7546a8) !important;
    color: #fff !important;
    font-size: 14px !important;
    font-weight: 700 !important;
    cursor: pointer !important;
    transition: all .25s ease !important;
}

#rental-detail-content .cancel-submit:hover {
    background: linear-gradient(135deg, #8958bd, #60358f) !important;
    color: #fff !important;
    transform: translateY(-2px) !important;
}

#rental-detail-content textarea.form-control {
    border: 1px solid #d9c7ed !important;
    border-radius: 9px !important;
}

#rental-detail-content textarea.form-control:focus {
    border-color: #9665c7 !important;
    box-shadow: 0 0 0 3px rgba(150, 101, 199, .15) !important;
}
.cancel-reason-input {
    display: block;
    width: 100%;
    min-height: 120px;
    padding: 14px 16px;
    margin: 12px 0;
    border: 1px solid #ddd6fe;
    border-radius: 12px;
    background: #faf9ff;
    color: #333;
    font-family: inherit;
    font-size: 14px;
    line-height: 1.6;
    resize: vertical;
    outline: none;
    box-sizing: border-box;
    transition: all 0.2s ease;
}

.cancel-reason-input::placeholder {
    color: #a8a1bd;
}

#rental-detail-content .cancel-reason-error {
    margin: -4px 0 0 !important;
    color: #bd4655 !important;
    font-size: 13px !important;
}

.cancel-reason-input:focus {
    border-color: #8b5cf6;
    background: #fff;
    box-shadow: 0 0 0 3px rgba(139, 92, 246, 0.12);
}
/* Responsive */
@media (max-width: 576px) {
    #rental-detail-content h2 {
        font-size: 25px !important;
    }

    #rental-detail-content h4 {
        font-size: 20px !important;
    }

    #rental-detail-content h5 {
        font-size: 17px !important;
    }

    #rental-detail-content .review-section {
        padding: 15px !important;
    }

    #rental-detail-content .review-heading {
        font-size: 18px !important;
    }

    #rental-detail-content .review-submit,
    #rental-detail-content .cancel-submit {
        width: 100% !important;
    }
}
</style>

<?php if ($isAjax): ?>

    <button type="button"
            class="btn btn-outline-secondary mb-3"
            data-back-history>
        ← Quay lại
    </button>

<?php endif; ?>

<div id="rental-detail-content">

    <div class="container" style="padding:40px 15px;">

        <h2>Chi tiết phiếu thuê</h2>

        <?php if ($reviewSuccess): ?>

            <div class="alert alert-success">
                <i class="fas fa-check-circle"></i>
                Cảm ơn bạn! Đánh giá trang phục đã được gửi thành công.
            </div>

        <?php endif; ?>

        <?php if (isset($_GET['cancel']) && $_GET['cancel'] === 'success'): ?>

            <div class="alert alert-success">
                Yêu cầu hủy đã được gửi thành công.
                Vui lòng chờ nhân viên xử lý.
            </div>

        <?php endif; ?>

        <?php if (!empty($error)): ?>

            <div class="alert alert-danger">
                <?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?>
            </div>

        <?php endif; ?>

        <div style="
            background:#fff;
            border:1px solid #eee;
            border-radius:12px;
            padding:24px;
            margin-top:20px;
        ">

            <h4>
                Mã phiếu:
                PT<?= str_pad($rental['id'], 5, '0', STR_PAD_LEFT) ?>
            </h4>

            <p>
                Trạng thái:
                <strong>
                    <?= htmlspecialchars(
                        detail_status($rental['status']),
                        ENT_QUOTES,
                        'UTF-8'
                    ) ?>
                </strong>
            </p>

            <p>
                Ngày tạo:
                <?= date('d/m/Y H:i', strtotime($rental['created_at'])) ?>
            </p>

            <p>
                Ngày nhận:
                <?= date('d/m/Y', strtotime($rental['receive_date'])) ?>
            </p>

            <p>
                Ngày trả:
                <?= date('d/m/Y', strtotime($rental['return_date'])) ?>
            </p>

            <hr>

            <h5>Danh sách trang phục</h5>

            <?php foreach ($items as $item): ?>

                <div style="
                    padding:15px 0;
                    border-bottom:1px solid #eee;
                ">

                    <strong>
                        <?= htmlspecialchars(
                            $item['name'] ?? 'Trang phục không còn tồn tại',
                            ENT_QUOTES,
                            'UTF-8'
                        ) ?>
                    </strong>

                    <p>
                        Số lượng:
                        <?= (int)$item['quantity'] ?>

                        | Size:
                        <?= htmlspecialchars(
                            $item['selected_size'] ?? '—',
                            ENT_QUOTES,
                            'UTF-8'
                        ) ?>
                    </p>

                    <p>
                        Đơn giá:
                        <?= format_price($item['unit_price']) ?>đ
                    </p>

                    <p>
                        Thành tiền:
                        <?= format_price($item['subtotal']) ?>đ
                    </p>

                    <?php if ($rental['status'] === 'returned'): ?>

                        <?php
                        $reviewStmt = $conn->prepare("
                            SELECT rating, comment, created_at
                            FROM reviews
                            WHERE rental_item_id = ?
                              AND customer_id = ?
                            LIMIT 1
                        ");

                        $reviewStmt->bind_param(
                            'ii',
                            $item['id'],
                            $customerId
                        );

                        $reviewStmt->execute();

                        $existingReview = $reviewStmt
                            ->get_result()
                            ->fetch_assoc();
                        ?>

                        <div class="review-section">

                            <div class="review-heading">
                                <i class="fas fa-star"></i>
                                Đánh giá trang phục
                            </div>

                            <div class="review-product-name">
                                <?= htmlspecialchars(
                                    $item['name'] ?? 'Trang phục',
                                    ENT_QUOTES,
                                    'UTF-8'
                                ) ?>
                            </div>

                            <?php if ($existingReview): ?>

                                <div class="review-existing">

                                    <div class="review-existing-title">
                                        <i class="fas fa-check-circle"
                                           style="color:#4b9b72;"></i>
                                        Đánh giá của bạn
                                    </div>

                                    <div class="review-stars">
                                        <?= str_repeat(
                                            '★',
                                            (int)$existingReview['rating']
                                        ) ?><?= str_repeat(
                                            '☆',
                                            5 - (int)$existingReview['rating']
                                        ) ?>
                                    </div>

                                    <?php if (!empty($existingReview['comment'])): ?>

                                        <div class="review-comment">
                                            <?= nl2br(htmlspecialchars(
                                                $existingReview['comment'],
                                                ENT_QUOTES,
                                                'UTF-8'
                                            )) ?>
                                        </div>

                                    <?php else: ?>

                                        <div class="review-comment"
                                             style="color:#999;font-style:italic;">
                                            Không có nhận xét.
                                        </div>

                                    <?php endif; ?>

                                    <div class="review-date">
                                        <i class="far fa-clock"></i>
                                        Đã đánh giá vào
                                        <?= date(
                                            'd/m/Y H:i',
                                            strtotime($existingReview['created_at'])
                                        ) ?>
                                    </div>

                                </div>

                            <?php else: ?>

                                <form method="POST"
                                      action="rental_detail.php?id=<?= $rentalId ?>"
                                      class="review-form">

                                    <?php customer_csrf_field(); ?>

                                    <input type="hidden"
                                           name="action"
                                           value="submit_review">

                                    <input type="hidden"
                                           name="rental_item_id"
                                           value="<?= (int)$item['id'] ?>">

                                    <div class="review-form-group">

                                        <label>
                                            Bạn cảm thấy thế nào về trang phục?
                                        </label>

                                        <select name="rating" required>
                                            <option value="">
                                                -- Chọn mức đánh giá --
                                            </option>
                                            <option value="5">
                                                5 sao - Rất hài lòng
                                            </option>
                                            <option value="4">
                                                4 sao - Hài lòng
                                            </option>
                                            <option value="3">
                                                3 sao - Bình thường
                                            </option>
                                            <option value="2">
                                                2 sao - Không hài lòng
                                            </option>
                                            <option value="1">
                                                1 sao - Rất không hài lòng
                                            </option>
                                        </select>

                                        <p class="review-rating-error" role="alert" hidden>
                                            Vui lòng chọn số sao trước khi gửi đánh giá.
                                        </p>

                                    </div>

                                    <div class="review-form-group">

                                        <label>Nhận xét của bạn</label>

                                        <textarea
                                            name="comment"
                                            maxlength="500"
                                            placeholder="Chất lượng trang phục, kiểu dáng, tình trạng khi nhận hàng..."
                                        ></textarea>

                                    </div>

                                    <button type="submit"
                                            class="review-submit">
                                        <i class="fas fa-paper-plane"></i>
                                        Gửi đánh giá
                                    </button>

                                </form>

                            <?php endif; ?>

                        </div>

                    <?php endif; ?>

                </div>

            <?php endforeach; ?>

            <?php if ($rental['status'] !== 'returned'): ?>

                <div class="review-notice">
                    <i class="fas fa-info-circle"></i>
                    Bạn chỉ có thể đánh giá trang phục sau khi phiếu thuê
                    được cập nhật sang trạng thái Đã hoàn trả.
                </div>

            <?php endif; ?>

            <hr>

            <h5>Thông tin chi phí</h5>

            <p>
                Tiền thuê:
                <?= format_price($rental['rental_amount']) ?>đ
            </p>

            <p>
                Tiền cọc:
                <?= format_price($rental['deposit_amount']) ?>đ
            </p>

            <p>
                Giảm giá:
                <?= format_price($rental['discount']) ?>đ
            </p>

            <p>
                <strong>
                    Tổng tiền:
                    <?= format_price($rental['final_amount']) ?>đ
                </strong>
            </p>

            <p>
                Tiền đã thanh toán:
                <?= format_price($rental['paid_amount']) ?>đ
            </p>

            <p>
                Trạng thái thanh toán:
                <?= htmlspecialchars(
                    $rental['payment_status'],
                    ENT_QUOTES,
                    'UTF-8'
                ) ?>
            </p>

            <hr>

            <h5>Lịch sử thanh toán</h5>

            <?php if (empty($payments)): ?>

                <p>Chưa có giao dịch.</p>

            <?php else: ?>

                <?php foreach ($payments as $payment): ?>

                    <div style="
                        padding:10px 0;
                        border-bottom:1px solid #eee;
                    ">

                        <strong>
                            <?= payment_type_label($payment['payment_type']) ?>
                        </strong>

                        <p>
                            Số tiền:
                            <?= format_price($payment['amount']) ?>đ
                        </p>

                        <p>
                            Phương thức:
                            <?= htmlspecialchars(
                                $payment['payment_method'],
                                ENT_QUOTES,
                                'UTF-8'
                            ) ?>
                        </p>

                        <p>
                            Mã giao dịch:
                            <?= htmlspecialchars(
                                $payment['transaction_code'] ?? '—',
                                ENT_QUOTES,
                                'UTF-8'
                            ) ?>
                        </p>

                        <p>
                            Thời gian:
                            <?= !empty($payment['paid_at'])
                                ? date(
                                    'd/m/Y H:i',
                                    strtotime($payment['paid_at'])
                                )
                                : '—' ?>
                        </p>

<p>
    Trạng thái:
    <?= htmlspecialchars(
        $payment['status'],
        ENT_QUOTES,
        'UTF-8'
    ) ?>
</p>

<?php
$canResumeDeposit = (
    ($payment['payment_type'] ?? '') === 'deposit'
    && ($payment['status'] ?? '') === 'pending'
    && ($rental['status'] ?? '') === 'pending'
    && !empty($rental['payment_deadline'])
    && strtotime($rental['payment_deadline']) > time()
);
?>

<?php if ($canResumeDeposit): ?>
    <a href="checkout.php?rental_id=<?= (int)$rental['id'] ?>"
       style="
           display:inline-flex;
           align-items:center;
           gap:8px;
           margin-top:8px;
           padding:10px 16px;
           background:#5B51A6;
           color:#fff;
           border-radius:8px;
           text-decoration:none;
           font-weight:600;
           font-size:14px;
       ">
        <i class="fas fa-qrcode"></i>
        Hoàn tất đặt cọc
    </a>
<?php endif; ?>

                    </div>

                <?php endforeach; ?>

            <?php endif; ?>

            <hr>

            <h5>Yêu cầu hủy phiếu thuê</h5>

            <?php if (($rental['cancel_request_status'] ?? 'none') === 'pending'): ?>
                <div class="alert alert-warning">
                    Yêu cầu hủy đang chờ nhân viên xác nhận.
                </div>

            <?php elseif (($rental['cancel_request_status'] ?? 'none') === 'approved'): ?>
                <div class="alert alert-success">
                    Yêu cầu hủy đã được chấp nhận.
                </div>

            <?php elseif (($rental['cancel_request_status'] ?? 'none') === 'rejected'): ?>
                <div class="alert alert-danger">
                    Yêu cầu hủy đã bị từ chối.
                </div>

            <?php elseif (
                $rental['status'] === 'deposited'
                && !empty($rental['cancel_deadline'])
                && strtotime($rental['cancel_deadline']) >= time()
                && empty($rental['cancel_request_status'])
            ): ?>

                <p>
                    Bạn có thể gửi yêu cầu hủy trước:
                    <strong>
                        <?= date(
                            'H:i d/m/Y',
                            strtotime($rental['cancel_deadline'])
                        ) ?>
                    </strong>
                </p>

                <form method="POST"
                     class="cancel-request-form"
                     action="<?= htmlspecialchars($_SERVER['SCRIPT_NAME'], ENT_QUOTES, 'UTF-8') ?>?id=<?= $rentalId ?><?= $isAjax ? '&ajax=1' : '' ?>">

                    <?php customer_csrf_field(); ?>

                    <input type="hidden"
                           name="action"
                           value="request_cancel">

                    <label>Lý do hủy phiếu thuê</label>

                    <textarea
                        name="cancel_reason"
                        class="cancel-reason-input"
                        placeholder="Vui lòng nhập lý do bạn muốn hủy phiếu thuê..."
                        maxlength="500"
                    ></textarea>

                    <p class="cancel-reason-error" role="alert" <?= $cancelReasonError === '' ? 'hidden' : '' ?>>
                        <?= htmlspecialchars($cancelReasonError, ENT_QUOTES, 'UTF-8') ?>
                    </p>

                    <button type="submit" class="cancel-submit">
                        <i class="fas fa-paper-plane"></i>
                        Gửi yêu cầu hủy
                    </button>

                </form>

            <?php else: ?>

                <p class="text-muted">
                    Phiếu thuê không còn trong thời hạn được phép
                    gửi yêu cầu hủy.
                </p>

            <?php endif; ?>

        </div>

    </div>

</div>

<script>
// =====================================================
// GỬI ĐÁNH GIÁ BẰNG AJAX
// Không tải lại toàn bộ trang profile
// =====================================================

document.addEventListener('submit', async function(e) {

    const form = e.target.closest('.review-form');

    if (!form) {
        return;
    }

    e.preventDefault();

    const button = form.querySelector('.review-submit');

    if (!button || button.disabled) {
        return;
    }

    button.disabled = true;
    button.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Đang gửi...';

    try {
        const formData = new FormData(form);

        const url = new URL(form.action, window.location.href);
        url.searchParams.set('ajax', '1');
        console.log('URL gửi yêu cầu hủy:', form.action);
        const response = await fetch(url.href, {
            method: 'POST',
            body: formData,
            headers: {
                'X-Requested-With': 'XMLHttpRequest'
            }
        });

        if (!response.ok) {
            throw new Error('Không thể gửi đánh giá. Vui lòng thử lại.');
        }

        const html = await response.text();

        const parser = new DOMParser();
        const doc = parser.parseFromString(html, 'text/html');

        const newContent = doc.querySelector('#rental-detail-content');
        const currentContent = document.querySelector('#rental-detail-content');

        if (!newContent || !currentContent) {
            throw new Error('Không thể cập nhật nội dung đánh giá.');
        }

        // Chỉ thay nội dung chi tiết phiếu thuê
        // Không thay thế sidebar hoặc toàn bộ profile
        currentContent.replaceWith(newContent);

    } catch (error) {
        alert(error.message);

        button.disabled = false;
        button.innerHTML = '<i class="fas fa-paper-plane"></i> Gửi đánh giá';
    }

});

document.addEventListener('invalid', function(e) {
    const rating = e.target;
    if (!rating.matches('.review-form select[name="rating"]')) {
        return;
    }

    const form = rating.closest('.review-form');
    const message = form.querySelector('.review-rating-error');
    if (message) {
        message.hidden = false;
    }
    rating.setCustomValidity('Vui lòng chọn số sao trước khi gửi đánh giá.');
}, true);

document.addEventListener('change', function(e) {
    const rating = e.target;
    if (!rating.matches('.review-form select[name="rating"]')) {
        return;
    }

    rating.setCustomValidity('');
    const message = rating.closest('.review-form').querySelector('.review-rating-error');
    if (message) {
        message.hidden = Boolean(rating.value);
    }
});

document.addEventListener('submit', function(e) {
    const form = e.target.closest('.cancel-request-form');
    if (!form) {
        return;
    }

    const reasonInput = form.querySelector('.cancel-reason-input');
    const reason = reasonInput.value.trim();
    const reasonLength = Array.from(reason).length;
    const message = form.querySelector('.cancel-reason-error');

    if (reasonLength === 0) {
        message.textContent = 'Vui lòng nhập lý do hủy thuê.';
    } else if (reasonLength < 5) {
        message.textContent = 'Lý do hủy phải có ít nhất 5 ký tự, không tính khoảng trắng.';
    } else {
        message.hidden = true;
        reasonInput.removeAttribute('aria-invalid');
        return;
    }

    e.preventDefault();
    message.hidden = false;
    reasonInput.setAttribute('aria-invalid', 'true');
    reasonInput.focus();
});

document.addEventListener('input', function(e) {
    if (!e.target.matches('.cancel-request-form .cancel-reason-input')) {
        return;
    }

    const message = e.target.closest('.cancel-request-form').querySelector('.cancel-reason-error');
    message.hidden = true;
    e.target.removeAttribute('aria-invalid');
});

</script>

<?php
if (!$isAjax) {
    include 'footer.php';
}
?>
