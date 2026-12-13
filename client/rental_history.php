
<?php
require_once '../customer_auth.php';
require_customer_login();

$customerId = (int)$_SESSION['customer_id'];

// Tự động hủy phiếu chưa thanh toán sau 15 phút
$conn->query("
    UPDATE rentals
    SET status = 'cancelled',
        cancel_reason = 'Hết thời hạn thanh toán 15 phút',
        cancelled_at = NOW(),
        updated_at = NOW()
    WHERE status = 'pending'
      AND payment_status = 'unpaid'
      AND payment_deadline IS NOT NULL
      AND payment_deadline < NOW()
");

// Bộ lọc trạng thái
$filter = $_GET['status'] ?? 'all';

$conditions = [
    'all' => '',
    'pending' => "AND r.status = 'pending'",
    'confirmed' => "AND r.status IN ('deposited','reserved','confirmed')",
    'renting' => "AND r.status IN ('picked_up','overdue')",
    'returned' => "AND r.status IN ('returned','completed')",
    'cancelled' => "AND r.status = 'cancelled'"
];

if (!isset($conditions[$filter])) {
    $filter = 'all';
}

$where = $conditions[$filter];

$sql = "
    SELECT r.*,
        CONCAT('PT', LPAD(r.id, 5, '0')) AS rental_code
    FROM rentals r
    WHERE r.customer_id = ?
    $where
    ORDER BY r.created_at DESC, r.id DESC
";

$stmt = $conn->prepare($sql);
$stmt->bind_param('i', $customerId);
$stmt->execute();

$rentals = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);

function history_status($status) {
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
?>

<div class="container" id="history-content" style="padding:40px 15px;">

    <h2>Lịch sử thuê trang phục</h2>
    <p>Theo dõi tình trạng các phiếu thuê của bạn.</p>

    <div style="display:flex;flex-wrap:wrap;gap:10px;margin:25px 0;">

        <?php
        $tabs = [
            'all' => 'Tất cả',
            'pending' => 'Chờ xác nhận',
            'confirmed' => 'Đã xác nhận',
            'renting' => 'Đang thuê',
            'returned' => 'Đã hoàn trả',
            'cancelled' => 'Đã hủy'
        ];
        ?>

        <?php foreach ($tabs as $key => $label): ?>

            <a href="profile.php?tab=history&status=<?= urlencode($key) ?>"
               data-status-tab
               style="
                    padding:10px 16px;
                    border-radius:20px;
                    text-decoration:none;
                    background:<?= $filter === $key ? '#6545bd' : '#f1eff8' ?>;
                    color:<?= $filter === $key ? '#fff' : '#333' ?>;
               ">
                <?= htmlspecialchars($label) ?>
            </a>

        <?php endforeach; ?>

    </div>

    <?php if (empty($rentals)): ?>

        <div class="alert alert-light">
            Bạn chưa có phiếu thuê trong trạng thái này.
        </div>

    <?php else: ?>

        <?php foreach ($rentals as $r): ?>

            <div style="
                border:1px solid #eee;
                border-radius:12px;
                padding:20px;
                margin-bottom:18px;
                background:#fff;
            ">

                <div style="display:flex;justify-content:space-between;flex-wrap:wrap;gap:10px;">

                    <div>
                        <strong>
                            <?= htmlspecialchars($r['rental_code']) ?>
                        </strong>

                        <p style="color:#888;margin:5px 0;">
                            Ngày tạo:
                            <?= date('d/m/Y H:i', strtotime($r['created_at'])) ?>
                        </p>
                    </div>

                    <strong style="color:#6545bd;">
                        <?= history_status($r['status']) ?>
                    </strong>

                </div>

                <hr>

                <p>
                    Ngày nhận:
                    <?= date('d/m/Y', strtotime($r['receive_date'])) ?>
                </p>

                <p>
                    Ngày trả:
                    <?= date('d/m/Y', strtotime($r['return_date'])) ?>
                </p>

                <p>
                    Tổng tiền:
                    <strong>
                        <?= format_price($r['final_amount']) ?>đ
                    </strong>
                </p>

                <?php if (($r['cancel_request_status'] ?? 'none') === 'pending'): ?>
                    <p style="color:#d28a24;">
                        Yêu cầu hủy đang chờ nhân viên xử lý.
                    </p>
                <?php endif; ?>

                <a href="rental_detail.php?id=<?= (int)$r['id'] ?>"
                   class="btn-view-detail"
                   data-detail-link>
                    Xem chi tiết phiếu thuê →
                </a>

            </div>

        <?php endforeach; ?>

    <?php endif; ?>

</div>


<style>
.btn-view-detail {
    display: inline-block;
    padding: 11px 20px;
    background: #6c5ce7;
    color: #fff;
    font-size: 14px;
    font-weight: 600;
    border: none;
    border-radius: 8px;
    text-decoration: none;
    transition: all 0.2s ease;
    box-shadow: 0 3px 8px rgba(108, 92, 231, 0.25);
}

.btn-view-detail:hover {
    background: #5544c7;
    color: #fff;
    transform: translateY(-2px);
    box-shadow: 0 5px 12px rgba(108, 92, 231, 0.3);
}
</style>


<script>
// =====================================
// 1. LỌC LỊCH SỬ THUÊ
// =====================================

document.addEventListener('click', async function(e) {

    const link = e.target.closest('a[data-status-tab]');

    if (!link) return;

    e.preventDefault();

    const content = document.getElementById('history-content');

    if (!content) return;

    try {

        const response = await fetch(link.href);

        if (!response.ok) {
            throw new Error('Không thể tải lịch sử thuê.');
        }

        const html = await response.text();

        const parser = new DOMParser();
        const doc = parser.parseFromString(html, 'text/html');

        const newContent = doc.getElementById('history-content');

        if (!newContent) {
            throw new Error('Không tìm thấy nội dung lịch sử thuê.');
        }

        content.innerHTML = newContent.innerHTML;

        history.pushState(
            { page: 'history' },
            '',
            link.href
        );

    } catch (error) {

        console.error(error);

    }

});


// =====================================
// 2. XỬ LÝ MỞ CHI TIẾT PHIẾU THUÊ
// =====================================

(function() {

    const content = document.getElementById('history-content');

    if (!content) return;

    let historyHTML = content.innerHTML;
    let historyURL = window.location.href;
    let currentDetailURL = '';

    // Tạo nút quay lại
    function createBackButton() {

        const button = document.createElement('button');

        button.type = 'button';
        button.setAttribute('data-back-history', '');

        button.textContent = '← Quay lại lịch sử thuê';

        button.style.cssText = `
            display: inline-flex;
            align-items: center;
            gap: 8px;
            padding: 11px 20px;
            margin-bottom: 20px;
            background: #f1eff8;
            color: #6545bd;
            font-size: 14px;
            font-weight: 600;
            border: 1px solid #e3dcf5;
            border-radius: 8px;
            cursor: pointer;
        `;

        return button;
    }


    // =====================================
    // 3. NHẤN XEM CHI TIẾT
    // =====================================

    document.addEventListener('click', async function(e) {

        const link = e.target.closest('a[data-detail-link]');

        if (!link) return;

        e.preventDefault();

        historyHTML = content.innerHTML;
        historyURL = window.location.href;

        try {

            // Tải trang chi tiết bằng AJAX
            const detailURL = new URL(link.href, window.location.href);

            detailURL.searchParams.set('ajax', '1');

            // Lưu URL chính xác của trang chi tiết
            currentDetailURL = detailURL.href;

            const response = await fetch(currentDetailURL);

            if (!response.ok) {
                throw new Error('Không thể tải chi tiết phiếu thuê.');
            }

            const html = await response.text();

            const parser = new DOMParser();
            const doc = parser.parseFromString(html, 'text/html');


            // =====================================
            // 4. NẠP CSS CHI TIẾT
            // =====================================

            doc.querySelectorAll('style').forEach(function(oldStyle, index) {

                const styleId = 'rental-detail-ajax-style-' + index;

                let newStyle = document.getElementById(styleId);

                if (!newStyle) {

                    newStyle = document.createElement('style');

                    newStyle.id = styleId;

                    document.head.appendChild(newStyle);

                }

                newStyle.textContent = oldStyle.textContent;

            });


            // =====================================
            // 5. LẤY NỘI DUNG CHI TIẾT
            // =====================================

            const detail = doc.getElementById('rental-detail-content');

            if (!detail) {
                throw new Error('Không tìm thấy nội dung chi tiết.');
            }


            // =====================================
            // 6. HIỂN THỊ TRONG PROFILE
            // =====================================

            content.replaceChildren();

            content.appendChild(createBackButton());

            const detailContent = document.importNode(detail, true);

            content.appendChild(detailContent);


            // =====================================
            // 7. GIỮ URL PROFILE.PHP
            // =====================================

            const rentalId = new URL(link.href).searchParams.get('id');

            const profileURL = new URL('profile.php', window.location.href);

            profileURL.searchParams.set('tab', 'history');
            profileURL.searchParams.set('from_profile', '1');
            profileURL.searchParams.set('rental_id', rentalId);

            history.pushState(
                {
                    page: 'detail',
                    rentalId: rentalId
                },
                '',
                profileURL.pathname + profileURL.search
            );

            window.scrollTo(0, 0);

        } catch (error) {

            alert(error.message);

            console.error(error);

        }

    });
// =====================================
// 7.1. GỬI YÊU CẦU HỦY BẰNG AJAX
// =====================================

document.addEventListener('submit', async function(e) {

    const form = e.target;

    // Kiểm tra form nằm bên trong phần chi tiết
    if (
        !form.closest('#rental-detail-content') ||
        form.querySelector('input[name="action"]')?.value !== 'request_cancel'
    ) {
        return;
    }

    e.preventDefault();

    const reasonInput = form.querySelector('.cancel-reason-input');
    const reason = reasonInput.value.trim();
    const reasonLength = Array.from(reason).length;
    const reasonError = form.querySelector('.cancel-reason-error');

    if (reasonLength === 0) {
        reasonError.textContent = 'Vui lòng nhập lý do hủy thuê.';
        reasonError.hidden = false;
        return;
    }

    if (reasonLength < 5) {
        reasonError.textContent = 'Lý do hủy phải có ít nhất 5 ký tự, không tính khoảng trắng.';
        reasonError.hidden = false;
        return;
    }

    reasonError.hidden = true;

    const submitButton = form.querySelector('button[type="submit"]');

    if (submitButton) {
        submitButton.disabled = true;
        submitButton.innerHTML =
            '<i class="fas fa-spinner fa-spin"></i> Đang gửi...';
    }

    try {

        if (!currentDetailURL) {
            throw new Error('Không xác định được đường dẫn chi tiết phiếu thuê.');
        }

        // Sử dụng URL chi tiết đã tải trước đó
        const submitURL = new URL(currentDetailURL);

        submitURL.searchParams.set('ajax', '1');

        console.log('URL gửi yêu cầu hủy:', submitURL.href);

        const response = await fetch(submitURL.href, {
            method: 'POST',
            body: new FormData(form),
            headers: {
                'X-Requested-With': 'XMLHttpRequest'
            }
        });

        const html = await response.text();

        if (!response.ok) {
            console.error('Lỗi máy chủ:', response.status, html);

            throw new Error(
                'Máy chủ trả về lỗi ' + response.status +
                '. Vui lòng kiểm tra Console.'
            );
        }

        const parser = new DOMParser();
        const doc = parser.parseFromString(html, 'text/html');

        const newDetail = doc.getElementById('rental-detail-content');

        if (!newDetail) {
            console.error('Phản hồi PHP:', html);

            throw new Error(
                'Không tìm thấy nội dung chi tiết phiếu thuê trong phản hồi PHP.'
            );
        }

        const oldDetail = content.querySelector('#rental-detail-content');

        if (!oldDetail) {
            throw new Error('Không tìm thấy nội dung chi tiết hiện tại.');
        }

        // Cập nhật riêng nội dung chi tiết
        const updatedDetail = document.importNode(newDetail, true);

        oldDetail.replaceWith(updatedDetail);

    } catch (error) {

        alert(error.message);
        console.error(error);

        if (submitButton) {
            submitButton.disabled = false;
            submitButton.innerHTML =
                '<i class="fas fa-paper-plane"></i> Gửi yêu cầu hủy';
        }

    }

});

document.addEventListener('input', function(e) {
    const reasonInput = e.target.closest('.cancel-request-form .cancel-reason-input');
    if (!reasonInput) return;

    const reasonError = reasonInput.form.querySelector('.cancel-reason-error');
    reasonError.hidden = true;
});

    // =====================================
    // 8. QUAY LẠI LỊCH SỬ THUÊ
    // =====================================

    document.addEventListener('click', function(e) {

        if (!e.target.closest('[data-back-history]')) return;

        content.innerHTML = historyHTML;

        const backURL = new URL(historyURL, window.location.href);

        history.pushState(
            { page: 'history' },
            '',
            backURL.pathname + backURL.search
        );

        window.scrollTo(0, 0);

    });


    // =====================================
    // 9. BACK / FORWARD TRÌNH DUYỆT
    // =====================================

    window.addEventListener('popstate', function(e) {

        if (e.state && e.state.page === 'history') {

            content.innerHTML = historyHTML;

        } else if (e.state && e.state.page === 'detail') {

            // Giữ giao diện chi tiết trong profile

        } else {

            location.reload();

        }

    });

})();
</script>
