<?php
require 'functions.php';
$me = require_login();

// ---- Hủy đơn / xác nhận đã nhận hàng ----
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $oid = (int)($_POST['order_id'] ?? 0);
    $act = $_POST['action'] ?? '';
    try {
        $pdo->beginTransaction();
        $st = $pdo->prepare('SELECT id, status FROM orders WHERE id = ? AND customer_id = ? FOR UPDATE');
        $st->execute([$oid, $me['id']]);
        $o = $st->fetch();
        if (!$o) {
            flash('error', 'Không tìm thấy đơn hàng.');
        } elseif ($act === 'cancel' && $o['status'] === 'pending') {
            $pdo->prepare("UPDATE orders SET status = 'cancelled' WHERE id = ?")->execute([$oid]);
            $pdo->prepare('UPDATE products p JOIN order_items oi ON oi.product_id = p.id
                           SET p.stock = p.stock + oi.quantity WHERE oi.order_id = ?')->execute([$oid]);
            notify($me['id'], 'Bạn đã hủy đơn hàng #' . $oid . '.', 'orders.php#order-' . $oid);
            flash('success', 'Đã hủy đơn hàng #' . $oid . '.');
        } elseif ($act === 'received' && $o['status'] === 'shipping') {
            $pdo->prepare("UPDATE orders SET status = 'completed' WHERE id = ?")->execute([$oid]);
            notify($me['id'], 'Đơn hàng #' . $oid . ' đã hoàn thành. Hãy đánh giá sản phẩm bạn đã mua nhé!', 'orders.php#order-' . $oid);
            flash('success', 'Cảm ơn bạn! Giờ bạn có thể đánh giá các sản phẩm trong đơn.');
        } else {
            flash('error', 'Không thể thực hiện thao tác với trạng thái đơn hiện tại.');
        }
        $pdo->commit();
    } catch (Throwable $ex) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        flash('error', 'Có lỗi xảy ra, vui lòng thử lại.');
    }
    redirect('orders.php');
}

$st = $pdo->prepare('SELECT * FROM orders WHERE customer_id = ? ORDER BY created_at DESC, id DESC');
$st->execute([$me['id']]);
$orders = $st->fetchAll();

$itemsByOrder = [];
if ($orders) {
    $ids = array_column($orders, 'id');
    $in = implode(',', array_fill(0, count($ids), '?'));
    $st = $pdo->prepare("SELECT * FROM order_items WHERE order_id IN ($in)");
    $st->execute($ids);
    foreach ($st->fetchAll() as $it) $itemsByOrder[$it['order_id']][] = $it;
}

$pageTitle = 'Lịch sử mua hàng';
include 'header.php';
?>
<main class="page">
    <h1>Lịch sử mua hàng</h1>
    <?php if (!$orders): ?>
        <p class="empty">Bạn chưa có đơn hàng nào. <a href="index.php#san-pham">Mua sắm ngay</a></p>
    <?php endif; ?>
    <?php foreach ($orders as $o): ?>
    <section class="box order" id="order-<?= $o['id'] ?>">
        <div class="order-head">
            <div>
                <strong>Đơn #<?= $o['id'] ?></strong>
                <small><?= date('d/m/Y H:i', strtotime($o['created_at'])) ?></small>
            </div>
            <span class="status status-<?= e($o['status']) ?>"><?= e(ORDER_STATUS[$o['status']] ?? $o['status']) ?></span>
        </div>
        <?php foreach ($itemsByOrder[$o['id']] ?? [] as $it): ?>
            <div class="sum-row">
                <span><a href="product.php?id=<?= $it['product_id'] ?>"><?= e($it['product_name']) ?></a> × <?= (int)$it['quantity'] ?>
                    <?php if ($o['status'] === 'completed'): ?> · <a href="product.php?id=<?= $it['product_id'] ?>#danh-gia">Đánh giá</a><?php endif; ?>
                </span>
                <span><?= money($it['price'] * $it['quantity']) ?></span>
            </div>
        <?php endforeach; ?>
        <div class="sum-row total"><span>Tổng cộng (<?= $o['payment_method'] === 'cod' ? 'COD' : 'Chuyển khoản' ?>)</span><span><?= money($o['total']) ?></span></div>
        <p class="hint">Giao tới: <?= e($o['receiver_name']) ?> · <?= e($o['phone']) ?> · <?= e($o['address']) ?></p>

        <?php if (in_array($o['status'], ['pending', 'shipping'], true)): ?>
        <form method="post" class="inline" onsubmit="return confirm('Bạn chắc chắn muốn thực hiện thao tác này?')">
            <?= csrf_field() ?>
            <input type="hidden" name="order_id" value="<?= $o['id'] ?>">
            <?php if ($o['status'] === 'pending'): ?>
                <button class="btn-small danger" name="action" value="cancel">Hủy đơn</button>
            <?php else: ?>
                <button class="btn-small" name="action" value="received">Đã nhận hàng</button>
            <?php endif; ?>
        </form>
        <?php endif; ?>
    </section>
    <?php endforeach; ?>
</main>
<?php include 'footer.php';
