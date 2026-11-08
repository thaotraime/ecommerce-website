<?php
session_start();

// Kiểm tra: Nếu chưa đăng nhập HOẶC không phải admin thì chặn truy cập
if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'admin') {
    echo "<h2 style='color:red;'>Truy cập bị từ chối! Bạn không có quyền vào trang này.</h2>";
    echo "<a href='index.php'>Quay lại trang chủ</a>";
    exit;
}
?>
<!DOCTYPE html>
<html lang="vi">
<head><title>Trang Quản Trị Hệ Thống</title></head>
<body>
    <h1 style="color: darkblue;">Bảng Điều Khiển Admin (Dashboard)</h1>
    <p>Xin chào Sếp: <?php echo htmlspecialchars($_SESSION['username']); ?></p>
    <ul>
        <li>Quản lý sản phẩm thương mại điện tử</li>
        <li>Quản lý đơn hàng</li>
        <li>Quản lý thành viên</li>
    </ul>
    <a href="index.php">Xem trang chủ khách</a> | <a href="logout.php">Đăng xuất</a>
</body>
</html>
