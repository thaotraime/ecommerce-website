<?php
require 'functions.php';
if ($_SERVER['REQUEST_METHOD'] !== 'POST') redirect('cart.php');
csrf_check();

$back = safe_redirect($_POST['back'] ?? '', 'cart.php');
$me = current_customer();
if (!$me) {
    flash('error', 'Vui lòng đăng nhập để thêm sản phẩm vào giỏ hàng.');
    redirect('login.php?redirect=' . urlencode($back));
}

$action = $_POST['action'] ?? '';
$pid    = (int)($_POST['product_id'] ?? 0);
$qty    = max(1, (int)($_POST['qty'] ?? 1));

$st = $pdo->prepare('SELECT id, name, stock, status FROM products WHERE id = ?');
$st->execute([$pid]);
$p = $st->fetch();

if ($action === 'remove') {
    $pdo->prepare('DELETE FROM cart_items WHERE customer_id = ? AND product_id = ?')->execute([$me['id'], $pid]);
    flash('success', 'Đã xóa sản phẩm khỏi giỏ hàng.');
    redirect($back);
}

if (!$p || $p['status'] !== 'active') {
    flash('error', 'Sản phẩm không tồn tại hoặc đã ngừng bán.');
    redirect($back);
}
if ($p['stock'] <= 0) {
    flash('error', '"' . $p['name'] . '" đã hết hàng.');
    redirect($back);
}

if ($action === 'add') {
    $st = $pdo->prepare('SELECT quantity FROM cart_items WHERE customer_id = ? AND product_id = ?');
    $st->execute([$me['id'], $pid]);
    $newQty = (int)$st->fetchColumn() + $qty;
    $clamped = $newQty > $p['stock'];
    $newQty = min($newQty, (int)$p['stock']);
    $pdo->prepare('INSERT INTO cart_items (customer_id, product_id, quantity) VALUES (?,?,?)
                   ON DUPLICATE KEY UPDATE quantity = VALUES(quantity)')->execute([$me['id'], $pid, $newQty]);
    if ($clamped) flash('warning', 'Chỉ còn ' . $p['stock'] . ' sản phẩm "' . $p['name'] . '", giỏ hàng đã được điều chỉnh.');
    else          flash('success', 'Đã thêm "' . $p['name'] . '" vào giỏ hàng.');
} elseif ($action === 'update') {
    $newQty = min($qty, (int)$p['stock']);
    $pdo->prepare('UPDATE cart_items SET quantity = ? WHERE customer_id = ? AND product_id = ?')->execute([$newQty, $me['id'], $pid]);
    if ($newQty < $qty) flash('warning', 'Chỉ còn ' . $p['stock'] . ' sản phẩm "' . $p['name'] . '" trong kho.');
    else                flash('success', 'Đã cập nhật số lượng.');
}
redirect($back);
