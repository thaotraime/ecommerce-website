<?php
require_once __DIR__ . '/db.php';
if (session_status() === PHP_SESSION_NONE) session_start();

const ORDER_STATUS = [
    'pending'   => 'Chờ xác nhận',
    'confirmed' => 'Đã xác nhận',
    'shipping'  => 'Đang giao',
    'completed' => 'Hoàn thành',
    'cancelled' => 'Đã hủy',
];

function e($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function money($n) { return number_format((float)$n, 0, ',', '.') . ' đ'; }
function stars($n) { $n = (int)round($n); return str_repeat('★', $n) . str_repeat('☆', 5 - $n); }
function redirect($url) { header('Location: ' . $url); exit; }
function flash($type, $msg) { $_SESSION['flash'][] = ['type' => $type, 'msg' => $msg]; }

// Chỉ cho phép chuyển hướng nội bộ (chống open redirect)
function safe_redirect($url, $default = 'index.php') {
    $url = (string)$url;
    if ($url === '' || preg_match('#^[a-z][a-z0-9+.\-]*:|^//|\\\\|[\r\n]#i', $url)) return $default;
    return $url;
}
function current_page() {
    $path = basename(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));
    $q = parse_url($_SERVER['REQUEST_URI'], PHP_URL_QUERY);
    return $path . ($q ? '?' . $q : '');
}

// ---- CSRF ----
function csrf_token() {
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16));
    return $_SESSION['csrf'];
}
function csrf_field() { return '<input type="hidden" name="csrf" value="' . csrf_token() . '">'; }
function csrf_check() {
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && !hash_equals($_SESSION['csrf'] ?? '', $_POST['csrf'] ?? '')) {
        http_response_code(419);
        die('Phiên làm việc không hợp lệ, vui lòng tải lại trang và thử lại.');
    }
}

// ---- Avatar & Hồ sơ người bán ----
function ensure_avatar_column(PDO $pdo, string $table): bool {
    static $cache = [];
    if (isset($cache[$table])) return $cache[$table];
    if (!in_array($table, ['customers', 'users_new'], true)) return false;
    try {
        $col = $pdo->query("SHOW COLUMNS FROM `$table` LIKE 'avatar'")->fetch();
        if (!$col) {
            $after = $table === 'customers' ? 'full_name' : 'shop_name';
            $pdo->exec("ALTER TABLE `$table` ADD COLUMN `avatar` VARCHAR(255) NULL AFTER `$after`");
            $col = $pdo->query("SHOW COLUMNS FROM `$table` LIKE 'avatar'")->fetch();
        }
        return $cache[$table] = (bool)$col;
    } catch (Throwable $e) {
        return $cache[$table] = false;
    }
}

function avatar_url_from_dir(?string $filename, string $relDir): ?string {
    $fn = basename((string)$filename);
    if ($fn === '') return null;
    $full = __DIR__ . '/' . trim($relDir, '/') . '/' . $fn;
    return is_file($full) ? (trim($relDir, '/') . '/' . rawurlencode($fn)) : null;
}

function customer_avatar_url(?string $filename): ?string {
    return avatar_url_from_dir($filename, 'uploads/avatars');
}

function seller_avatar_url(?string $filename): ?string {
    return avatar_url_from_dir($filename, 'use/uploads/avatars');
}

function render_avatar(?string $url, string $name = '', string $class = 'nav-avatar'): string {
    $alt = e($name !== '' ? $name : 'Avatar');
    if ($url !== null && $url !== '') {
        return '<span class="avatar-wrap ' . e($class) . '"><img src="' . e($url) . '" alt="' . $alt . '" loading="lazy"></span>';
    }
    return '<span class="avatar-wrap avatar-default ' . e($class) . '" aria-label="' . $alt . '">'
         . '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
         . '<path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/>'
         . '<circle cx="12" cy="7" r="4"/>'
         . '</svg></span>';
}

function delete_avatar_file(?string $filename, string $absDir): void {
    $fn = basename((string)$filename);
    if ($fn === '') return;
    $path = rtrim($absDir, '/\\') . '/' . $fn;
    if (is_file($path)) @unlink($path);
}

function process_avatar_upload(string $field, string $absDir, string &$error): ?string {
    if (empty($_FILES[$field]) || ($_FILES[$field]['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return null;
    }
    $f = $_FILES[$field];
    $maxSize = 3 * 1024 * 1024;
    if ($f['error'] === UPLOAD_ERR_INI_SIZE || $f['error'] === UPLOAD_ERR_FORM_SIZE || ($f['size'] ?? 0) > $maxSize) {
        $error = 'Ảnh đại diện vượt quá dung lượng tối đa 3MB.';
        return null;
    }
    if ($f['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) {
        $error = 'Không thể tải ảnh đại diện lên, vui lòng thử lại.';
        return null;
    }
    $allowed = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif'];
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']);
    if (!isset($allowed[$mime]) || !@getimagesize($f['tmp_name'])) {
        $error = 'Ảnh đại diện phải là định dạng JPG, PNG, WEBP hoặc GIF hợp lệ.';
        return null;
    }
    if (!is_dir($absDir)) @mkdir($absDir, 0755, true);
    $parentHt = dirname($absDir) . '/.htaccess';
    if (is_dir(dirname($absDir)) && !is_file($parentHt)) {
        @file_put_contents($parentHt, "php_flag engine off\nRemoveHandler .php .phtml .php3 .php5\nOptions -ExecCGI\n");
    }
    $name = bin2hex(random_bytes(16)) . '.' . $allowed[$mime];
    if (!move_uploaded_file($f['tmp_name'], rtrim($absDir, '/\\') . '/' . $name)) {
        $error = 'Không thể lưu ảnh đại diện, hãy kiểm tra quyền ghi thư mục.';
        return null;
    }
    return $name;
}

function resolve_product_image_url(?string $img): string {
    $img = (string)$img;
    if ($img === '') return '';
    return (str_starts_with($img, 'http') || str_starts_with($img, 'use/'))
        ? $img
        : 'use/uploads/products/' . ltrim($img, '/');
}

function get_seller_profile(PDO $pdo, int $sellerId): ?array {
    if ($sellerId <= 0) return null;
    $hasAvatar = ensure_avatar_column($pdo, 'users_new');
    $cols = 'id, username, email, role, shop_name, created_at' . ($hasAvatar ? ', avatar' : '');
    $st = $pdo->prepare("SELECT $cols FROM users_new WHERE id = ?");
    $st->execute([$sellerId]);
    $seller = $st->fetch();
    if (!$seller) return null;

    $jsonFile = __DIR__ . '/use/seller_profiles.json';
    $allProfiles = is_file($jsonFile) ? (json_decode((string)file_get_contents($jsonFile), true) ?: []) : [];
    $extra = $allProfiles[(string)$sellerId] ?? [];

    $seller['display_name'] = trim((string)($seller['shop_name'] ?? '')) !== '' ? $seller['shop_name'] : $seller['username'];
    $seller['avatar'] = $seller['avatar'] ?? ($extra['avatar'] ?? null);
    $seller['avatar_url'] = seller_avatar_url($seller['avatar']);
    $seller['province_name'] = '';
    $provId = (int)($extra['province_id'] ?? 0);
    if ($provId > 0) {
        try {
            $stP = $pdo->prepare('SELECT full_name FROM provinces WHERE id = ?');
            $stP->execute([$provId]);
            $seller['province_name'] = (string)($stP->fetchColumn() ?: '');
        } catch (Throwable $e) {}
    }
    return $seller;
}

function get_seller_stats(PDO $pdo, int $sellerId): array {
    $stProd = $pdo->prepare("SELECT COUNT(*) FROM products WHERE user_id = ? AND status = 'active'");
    $stProd->execute([$sellerId]);
    $productCount = (int)$stProd->fetchColumn();

    $stRev = $pdo->prepare(
        "SELECT COUNT(r.id) AS total_reviews,
                ROUND(AVG(r.rating), 1) AS avg_rating,
                COALESCE(SUM(CASE WHEN r.rating >= 4 THEN 1 ELSE 0 END), 0) AS positive_count,
                COALESCE(SUM(CASE WHEN r.rating = 3 THEN 1 ELSE 0 END), 0) AS neutral_count,
                COALESCE(SUM(CASE WHEN r.rating <= 2 THEN 1 ELSE 0 END), 0) AS negative_count
         FROM reviews r
         JOIN products p ON p.id = r.product_id
         WHERE p.user_id = ?"
    );
    $stRev->execute([$sellerId]);
    $rev = $stRev->fetch() ?: [];

    $stOrd = $pdo->prepare(
        "SELECT COUNT(DISTINCT o.id) AS total_orders,
                COUNT(DISTINCT CASE WHEN o.status <> 'pending' THEN o.id END) AS responded_orders
         FROM orders o
         JOIN order_items oi ON oi.order_id = o.id
         JOIN products p ON p.id = oi.product_id
         WHERE p.user_id = ?"
    );
    $stOrd->execute([$sellerId]);
    $ord = $stOrd->fetch() ?: [];

    $totalOrders = (int)($ord['total_orders'] ?? 0);
    $respondedOrders = (int)($ord['responded_orders'] ?? 0);
    $responseRate = $totalOrders > 0 ? (int)round(($respondedOrders / $totalOrders) * 100) : null;

    return [
        'product_count'    => $productCount,
        'total_reviews'    => (int)($rev['total_reviews'] ?? 0),
        'avg_rating'       => $rev['avg_rating'] !== null ? (float)$rev['avg_rating'] : null,
        'positive_count'   => (int)($rev['positive_count'] ?? 0),
        'neutral_count'    => (int)($rev['neutral_count'] ?? 0),
        'negative_count'   => (int)($rev['negative_count'] ?? 0),
        'total_orders'     => $totalOrders,
        'responded_orders' => $respondedOrders,
        'response_rate'    => $responseRate,
    ];
}

function render_seller_rating_block(array $stats): string {
    if ($stats['total_reviews'] > 0) {
        $main = '<span class="star">★ ' . number_format($stats['avg_rating'], 1) . '</span> '
              . '<small style="font-weight:500;color:var(--muted);">(' . (int)$stats['total_reviews'] . ')</small>';
    } else {
        $main = '<span style="color:var(--muted);font-weight:500;">Chưa có</span>';
    }
    return '<span class="stat-val">' . $main . '</span>'
         . '<div class="rating-pills">'
         . '<span class="r-pill pos" title="Đánh giá 4–5 sao">Tích cực: ' . (int)$stats['positive_count'] . '</span>'
         . '<span class="r-pill neu" title="Đánh giá 3 sao">Trung bình: ' . (int)$stats['neutral_count'] . '</span>'
         . '<span class="r-pill neg" title="Đánh giá 1–2 sao">Tiêu cực: ' . (int)$stats['negative_count'] . '</span>'
         . '</div>';
}

function render_seller_response_block(array $stats): string {
    if ($stats['response_rate'] !== null) {
        return '<span class="stat-val" title="Tính theo tỷ lệ đơn hàng shop đã tiếp nhận xử lý">'
             . (int)$stats['response_rate'] . '%'
             . '<small style="display:block;font-weight:400;font-size:.8rem;color:var(--muted);">'
             . '(' . (int)$stats['responded_orders'] . '/' . (int)$stats['total_orders'] . ' đơn)</small></span>';
    }
    return '<span class="stat-val" title="Chưa có đơn hàng nào"><span style="color:var(--muted);font-weight:500;">Chưa có</span></span>';
}

// ---- Xác thực ----
function current_customer() {
    global $pdo;
    static $c = false;
    if ($c !== false) return $c;
    if (empty($_SESSION['customer_id'])) return $c = null;
    ensure_avatar_column($pdo, 'customers');
    $st = $pdo->prepare('SELECT * FROM customers WHERE id = ?');
    $st->execute([$_SESSION['customer_id']]);
    return $c = ($st->fetch() ?: null);
}
function require_login() {
    $me = current_customer();
    if (!$me) {
        flash('error', 'Vui lòng đăng nhập để tiếp tục.');
        redirect('login.php?redirect=' . urlencode(current_page()));
    }
    return $me;
}

// ---- Giỏ hàng / thông báo ----
function cart_count($cid) {
    global $pdo;
    $st = $pdo->prepare('SELECT COALESCE(SUM(quantity),0) FROM cart_items WHERE customer_id = ?');
    $st->execute([$cid]);
    return (int)$st->fetchColumn();
}
function unread_count($cid) {
    global $pdo;
    $st = $pdo->prepare('SELECT COUNT(*) FROM notifications WHERE customer_id = ? AND is_read = 0');
    $st->execute([$cid]);
    return (int)$st->fetchColumn();
}
function notify($cid, $message, $link = null) {
    global $pdo;
    $pdo->prepare('INSERT INTO notifications (customer_id, message, link) VALUES (?,?,?)')->execute([$cid, $message, $link]);
}

// Lấy giỏ hàng + kiểm tra tình trạng từng mặt hàng
function get_cart($cid) {
    global $pdo;
    $st = $pdo->prepare('SELECT c.quantity, p.id AS product_id, p.name, p.price, p.stock, p.status, p.image
                         FROM cart_items c JOIN products p ON p.id = c.product_id
                         WHERE c.customer_id = ? ORDER BY c.id DESC');
    $st->execute([$cid]);
    $items = $st->fetchAll();
    foreach ($items as &$it) {
        $it['problem'] = null;
        if ($it['status'] !== 'active')        $it['problem'] = 'Sản phẩm đã ngừng bán';
        elseif ($it['stock'] <= 0)             $it['problem'] = 'Sản phẩm đã hết hàng';
        elseif ($it['quantity'] > $it['stock']) $it['problem'] = 'Chỉ còn ' . $it['stock'] . ' sản phẩm trong kho';
        $it['subtotal'] = $it['price'] * $it['quantity'];
    }
    return $items;
}

// Đã mua hàng = có đơn "Hoàn thành" chứa sản phẩm này.
// (Khi test có thể đổi thành: o.status <> 'cancelled')
function has_purchased($cid, $pid) {
    global $pdo;
    $st = $pdo->prepare("SELECT 1 FROM order_items oi JOIN orders o ON o.id = oi.order_id
                         WHERE o.customer_id = ? AND oi.product_id = ? AND o.status = 'completed' LIMIT 1");
    $st->execute([$cid, $pid]);
    return (bool)$st->fetchColumn();
}

// ---- Địa chỉ: tỉnh/thành -> xã/phường ----
function get_provinces() {
    global $pdo;
    return $pdo->query('SELECT id, full_name FROM provinces ORDER BY name')->fetchAll();
}
function get_wards($provinceId) {
    global $pdo;
    $st = $pdo->prepare('SELECT id, name_with_type AS name FROM wards WHERE province_id = ? ORDER BY name');
    $st->execute([(int)$provinceId]);
    return $st->fetchAll();
}
// Trả về ['ward' => ..., 'province' => ...] nếu xã/phường thuộc đúng tỉnh/thành, ngược lại null
function find_location($provinceId, $wardId) {
    global $pdo;
    $st = $pdo->prepare('SELECT w.name_with_type AS ward, p.full_name AS province
                         FROM wards w JOIN provinces p ON p.id = w.province_id
                         WHERE w.id = ? AND p.id = ?');
    $st->execute([(int)$wardId, (int)$provinceId]);
    return $st->fetch() ?: null;
}
function full_address($street, array $loc) {
    return trim($street) . ', ' . $loc['ward'] . ', ' . $loc['province'];
}
