<?php
require 'functions.php';
$id = (int)($_GET['id'] ?? 0);

$sql = "SELECT p.*, c.name AS category_name,
          COALESCE((SELECT SUM(oi.quantity) FROM order_items oi JOIN orders o ON o.id = oi.order_id
                    WHERE oi.product_id = p.id AND o.status <> 'cancelled'), 0) AS sold,
          (SELECT ROUND(AVG(r.rating),1) FROM reviews r WHERE r.product_id = p.id) AS avg_rating,
          (SELECT COUNT(*) FROM reviews r WHERE r.product_id = p.id) AS review_count
        FROM products p LEFT JOIN categories c ON c.id = p.category_id
        WHERE p.id = ? AND p.status = 'active'";
$st = $pdo->prepare($sql);
$st->execute([$id]);
$p = $st->fetch();

if (!$p) {
    http_response_code(404);
    $pageTitle = 'Không tìm thấy sản phẩm';
    include 'header.php';
    echo '<main class="page"><p class="empty">Sản phẩm không tồn tại hoặc đã ngừng bán. <a href="index.php">Về trang chủ</a></p></main>';
    include 'footer.php';
    exit;
}

$me = current_customer();
$seller = get_seller_profile($pdo, (int)($p['user_id'] ?? 0));
$sellerStats = $seller ? get_seller_stats($pdo, (int)$seller['id']) : null;

// --- LẤY DANH SÁCH ẢNH SẢN PHẨM ---
$stImg = $pdo->prepare("SELECT image_path FROM product_images WHERE product_id = ? ORDER BY is_primary DESC, sort_order ASC, id ASC");
$stImg->execute([$id]);
$rawImages = $stImg->fetchAll(PDO::FETCH_COLUMN);

if (empty($rawImages) && !empty($p['image'])) {
    $rawImages[] = $p['image'];
}

$productImages = array_map(function($img) {
    return (str_starts_with($img, 'http') || str_starts_with($img, 'use/'))
           ? $img
           : 'use/uploads/products/' . ltrim($img, '/');
}, $rawImages);
// ----------------------------------


// ---- Gửi / sửa đánh giá ----
// ---- Gửi / sửa / xóa đánh giá ----
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $me = require_login();
    $action = $_POST['review_action'] ?? 'save';

    // 1. KIỂM TRA LỆNH XÓA TRƯỚC TIÊN
    if ($action === 'delete') {
        $stDel = $pdo->prepare('DELETE FROM reviews WHERE product_id = ? AND customer_id = ?');
        $stDel->execute([$id, $me['id']]);
        if ($stDel->rowCount() > 0) {
            flash('success', 'Đã xóa đánh giá của bạn.');
        } else {
            flash('error', 'Không tìm thấy đánh giá hoặc bạn không có quyền xóa.');
        }
        redirect('product.php?id=' . $id . '#danh-gia');
    }

    // 2. SAU ĐÓ MỚI XỬ LÝ THÊM / SỬA ĐÁNH GIÁ
    $rating  = (int)($_POST['rating'] ?? 0);
    $comment = trim($_POST['comment'] ?? '');
    if (!has_purchased($me['id'], $id)) {
        flash('error', 'Bạn chỉ có thể đánh giá sản phẩm sau khi đã mua và nhận hàng.');
    } elseif ($rating < 1 || $rating > 5) {
        flash('error', 'Vui lòng chọn số sao từ 1 đến 5.');
    } elseif (mb_strlen($comment) > 1000) {
        flash('error', 'Nội dung đánh giá tối đa 1000 ký tự.');
    } else {
        $pdo->prepare('INSERT INTO reviews (product_id, customer_id, rating, comment) VALUES (?,?,?,?)
                       ON DUPLICATE KEY UPDATE rating = VALUES(rating), comment = VALUES(comment), created_at = NOW()')
            ->execute([$id, $me['id'], $rating, $comment]);
        notify($me['id'], 'Cảm ơn bạn đã đánh giá "' . $p['name'] . '".', 'product.php?id=' . $id . '#danh-gia');
        flash('success', 'Đã lưu đánh giá của bạn.');
    }
    redirect('product.php?id=' . $id . '#danh-gia');
}


ensure_avatar_column($pdo, 'customers');
$st = $pdo->prepare('SELECT r.*, c.full_name, c.avatar AS customer_avatar FROM reviews r JOIN customers c ON c.id = r.customer_id
                     WHERE r.product_id = ? ORDER BY r.created_at DESC');
$st->execute([$id]);
$reviews = $st->fetchAll();

$myReview = null; $canReview = false;
if ($me) {
    $canReview = has_purchased($me['id'], $id);
    foreach ($reviews as $r) if ($r['customer_id'] == $me['id']) $myReview = $r;
}

$pageTitle = $p['name'];
include 'header.php';
?>

<style>
    .detail-image-box {
        display: flex;
        flex-direction: column;
        gap: 12px;
    }
    .detail-image {
        width: 100%;
        height: 380px !important;
        background: #ffffff !important;
        border: 1px solid #f1f5f9;
        border-radius: 10px;
        padding: 20px !important;
        display: flex !important;
        align-items: center;
        justify-content: center;
        overflow: hidden;
    }
    .detail-image img {
        max-width: 100% !important;
        max-height: 100% !important;
        width: auto !important;
        height: auto !important;
        object-fit: contain !important;
        transition: opacity 0.2s ease;
    }
    .detail-thumbs {
        display: flex;
        gap: 10px;
        flex-wrap: wrap;
    }
    .thumb-item {
        width: 64px;
        height: 64px;
        padding: 4px;
        object-fit: contain;
        background: #fff;
        border: 2px solid #e2e8f0;
        border-radius: 8px;
        cursor: pointer;
        transition: border-color 0.2s;
    }
    .thumb-item.active, .thumb-item:hover {
        border-color: #ef4444;
    }

      .btn-delete-review {
        background: transparent;
        border: 1px solid #fca5a5;
        color: #ef4444;
        padding: 3px 10px;
        border-radius: 6px;
        font-size: 13px;
        cursor: pointer;
        transition: all 0.2s;
    }
    .btn-delete-review:hover {
        background: #fef2f2;
        border-color: #ef4444;
    }
        .review-top {
        display: flex;
        justify-content: space-between;
        align-items: center;
        gap: 10px;
    }

</style>

<script>
    function changeDetailImg(el, src) {
        const mainImg = document.getElementById('mainProductImg');
        if (mainImg) mainImg.src = src;
        document.querySelectorAll('.thumb-item').forEach(item => item.classList.remove('active'));
        el.classList.add('active');
    }
</script>


<main class="page">
    <p class="breadcrumb"><a href="index.php">Trang chủ</a> › <a href="index.php?category=<?= (int)$p['category_id'] ?>#san-pham"><?= e($p['category_name'] ?? 'Sản phẩm') ?></a> › <?= e($p['name']) ?></p>

    <div class="detail">
<div class="detail-image-box">
    <div class="detail-image">
        <?php if (!empty($productImages)): ?>
            <img id="mainProductImg" src="<?= e($productImages[0]) ?>" alt="<?= e($p['name']) ?>">
        <?php else: ?>
            Chưa có ảnh
        <?php endif; ?>
    </div>

    <?php if (count($productImages) > 1): ?>
    <div class="detail-thumbs">
        <?php foreach ($productImages as $idx => $src): ?>
            <img src="<?= e($src) ?>" 
                 alt="<?= e($p['name']) ?>" 
                 class="thumb-item <?= $idx === 0 ? 'active' : '' ?>"
                 onclick="changeDetailImg(this, '<?= e($src) ?>')">
        <?php endforeach; ?>
    </div>
    <?php endif; ?>
</div>
        <div class="detail-info">
            <h1><?= e($p['name']) ?></h1>
            <p class="product-meta big">
                <span class="star"><?= $p['review_count'] ? stars($p['avg_rating']) . ' ' . $p['avg_rating'] . ' (' . $p['review_count'] . ' đánh giá)' : 'Chưa có đánh giá' ?></span>
                <span>Đã bán <?= (int)$p['sold'] ?></span>
            </p>
            <p class="detail-price"><?= money($p['price']) ?></p>
            <p>Danh mục: <strong><?= e($p['category_name'] ?? 'Chưa phân loại') ?></strong></p>
            <p>Tình trạng: <?= $p['stock'] > 0 ? '<strong class="ok">Còn ' . (int)$p['stock'] . ' sản phẩm</strong>' : '<strong class="bad">Hết hàng</strong>' ?></p>

            <?php if ($p['stock'] > 0): ?>
            <form method="post" action="cart_action.php" class="buy-form">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="add">
                <input type="hidden" name="product_id" value="<?= $p['id'] ?>">
                <input type="hidden" name="back" value="product.php?id=<?= $p['id'] ?>">
                <label>Số lượng
                    <input type="number" name="qty" value="1" min="1" max="<?= (int)$p['stock'] ?>">
                </label>
                <button class="btn-primary" type="submit">🛒 Thêm vào giỏ</button>
            </form>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($seller && $sellerStats): ?>
    <section class="box seller-card" aria-label="Thông tin người bán">
        <div class="seller-identity">
            <a class="seller-avatar-link" href="shop.php?id=<?= (int)$seller['id'] ?>" title="Xem hồ sơ shop <?= e($seller['display_name']) ?>">
                <?= render_avatar($seller['avatar_url'], $seller['display_name'], 'avatar-md') ?>
            </a>
            <div class="seller-meta">
                <h3><a href="shop.php?id=<?= (int)$seller['id'] ?>"><?= e($seller['display_name']) ?></a></h3>
                <div class="seller-sub">
                    <?= $seller['province_name'] !== '' ? e($seller['province_name']) . ' · ' : '' ?>Tham gia <?= date('d/m/Y', strtotime($seller['created_at'])) ?>
                </div>
                <a class="btn-shop-view" href="shop.php?id=<?= (int)$seller['id'] ?>">Xem hồ sơ shop</a>
            </div>
        </div>
        <div class="seller-stats">
            <div class="seller-stat">
                <span class="stat-label">Sản phẩm</span>
                <span class="stat-val"><?= (int)$sellerStats['product_count'] ?></span>
            </div>
            <div class="seller-stat">
                <span class="stat-label">Đánh giá trung bình</span>
                <?= render_seller_rating_block($sellerStats) ?>
            </div>
            <div class="seller-stat">
                <span class="stat-label">Tỷ lệ phản hồi</span>
                <?= render_seller_response_block($sellerStats) ?>
            </div>
        </div>
    </section>
    <?php endif; ?>

    <section class="box">
        <h2>Mô tả sản phẩm</h2>
        <p><?= $p['description'] ? nl2br(e($p['description'])) : 'Chưa có mô tả.' ?></p>
    </section>

    <section class="box" id="danh-gia">
        <h2>Đánh giá sản phẩm (<?= count($reviews) ?>)</h2>

        <?php if (!$me): ?>
            <p class="hint">Vui lòng <a href="login.php?redirect=<?= urlencode('product.php?id=' . $id . '#danh-gia') ?>">đăng nhập</a> để đánh giá sản phẩm.</p>
        <?php elseif (!$canReview): ?>
            <p class="hint">Bạn cần mua và nhận hàng (đơn ở trạng thái "Hoàn thành") để đánh giá sản phẩm này.</p>
        <?php else: ?>
            <form method="post" class="review-form">
                <?= csrf_field() ?>
                <p><strong><?= $myReview ? 'Chỉnh sửa đánh giá của bạn' : 'Viết đánh giá của bạn' ?></strong></p>
                <div class="star-input">
                    <?php for ($i = 5; $i >= 1; $i--): ?>
                        <input type="radio" id="s<?= $i ?>" name="rating" value="<?= $i ?>" <?= ($myReview['rating'] ?? 0) == $i ? 'checked' : '' ?> required>
                        <label for="s<?= $i ?>" title="<?= $i ?> sao">★</label>
                    <?php endfor; ?>
                </div>
                <textarea name="comment" rows="3" maxlength="1000" placeholder="Chia sẻ cảm nhận của bạn về sản phẩm..."><?= e($myReview['comment'] ?? '') ?></textarea>
                <button class="btn-primary" type="submit">Gửi đánh giá</button>
            </form>
        <?php endif; ?>

        <?php if (!$reviews): ?>
            <p class="empty">Chưa có đánh giá nào.</p>
        <?php endif; ?>
<?php foreach ($reviews as $r): ?>
    <div class="review">
        <div class="review-top">
            <div class="reviewer-row">
                <?= render_avatar(customer_avatar_url($r['customer_avatar'] ?? null), $r['full_name'], 'avatar-sm') ?>
                <div>
                    <strong><?= e($r['full_name']) ?></strong>
                    <span class="star"><?= stars($r['rating']) ?></span>
                    <small><?= date('d/m/Y H:i', strtotime($r['created_at'])) ?></small>
                </div>
            </div>

            <!-- Nút Xóa chỉ hiện khi đúng là chủ tài khoản -->
            <?php if ($me && (int)$r['customer_id'] === (int)$me['id']): ?>
                <form method="post" onsubmit="return confirm('Bạn có chắc muốn xóa đánh giá này?');">
                    <?= csrf_field() ?>
                    <input type="hidden" name="review_action" value="delete">
                    <button type="submit" class="btn-delete-review">Xóa</button>
                </form>
            <?php endif; ?>
        </div>

        <?php if ($r['comment']): ?>
            <p><?= nl2br(e($r['comment'])) ?></p>
        <?php endif; ?>
    </div>
<?php endforeach; ?>

    </section>
</main>
<?php include 'footer.php';
