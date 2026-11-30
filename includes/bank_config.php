<?php
/**
 * Helper cấu hình tài khoản ngân hàng Shop (VietQR) - Shared cho cả Admin và Client
 * Lưu trữ trong file JSON data/shop_bank.json
 * Không phụ thuộc DB, không sửa config.php
 */

function get_shop_bank_config(): array {
    $file = __DIR__ . '/../data/shop_bank.json';
    $default = [
        'bank_code' => 'MB',
        'account_number' => '0000000000',
        'account_name' => 'LUMIDRESS',
    ];
    if (!is_file($file)) {
        return $default;
    }
    $json = @file_get_contents($file);
    $data = $json ? json_decode($json, true) : null;
    return is_array($data) ? array_merge($default, $data) : $default;
}

function save_shop_bank_config(array $cfg): bool {
    $dir = __DIR__ . '/../data';
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }
    // Chỉ cho phép các key an toàn
    $allowed = ['bank_code', 'account_number', 'account_name'];
    $clean = [];
    foreach ($allowed as $k) {
        $clean[$k] = trim((string)($cfg[$k] ?? ''));
    }
    // Validate cơ bản
    if ($clean['bank_code'] === '' || $clean['account_number'] === '' || $clean['account_name'] === '') {
        return false;
    }
    // Số tài khoản chỉ chứa số
    if (!preg_match('/^\d+$/', $clean['account_number'])) {
        return false;
    }
    // Bank code whitelist (VietQR supported)
    $whitelist = ['MB', 'VC', 'TC', 'AB', 'VN', 'BV', 'CT', 'EB', 'LB', 'SB', 'VB', 'VP', 'BIDV', 'ICB', 'TCB', 'VIB', 'ACB', 'HDB', 'MSB', 'OCB', 'SHB', 'SSB', 'TPB', 'VPB', 'VBB', 'PGB', 'LPB', 'BAB', 'KLB', 'NAB', 'SCB', 'SGB', 'BVB', 'GPB', 'KVB', 'NVB', 'PVCB', 'BVB'];
    if (!in_array(strtoupper($clean['bank_code']), $whitelist, true)) {
        $clean['bank_code'] = 'MB'; // fallback an toàn
    }
    $clean['bank_code'] = strtoupper($clean['bank_code']);
    $clean['updated_at'] = date('Y-m-d H:i:s');
    $clean['updated_by'] = (int)($_SESSION['admin']['id'] ?? 0);
    $json = json_encode($clean, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    return @file_put_contents($dir . '/shop_bank.json', $json) !== false;
}

function build_vietqr_url(string $addInfo, int $amount = 0): string {
    $cfg = get_shop_bank_config();
    $bank = $cfg['bank_code'];
    $acc = $cfg['account_number'];
    $accName = rawurlencode($cfg['account_name']);
    $url = "https://img.vietqr.io/image/{$bank}-{$acc}-compact2.png";
    $params = [];
    if ($amount > 0) {
        $params[] = 'amount=' . $amount;
    }
    $params[] = 'addInfo=' . rawurlencode($addInfo);
    $params[] = 'accountName=' . $accName;
    return $url . '?' . implode('&', $params);
}