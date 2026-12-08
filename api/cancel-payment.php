<?php
/**
 * YoursSpeciallyJewellery - Payment Failure / Cancellation Handler
 * Marks failed or cancelled pending orders and releases any reserved coupon slots.
 */

header('Content-Type: application/json');

require_once dirname(__DIR__) . '/config/config.php';
require_once dirname(__DIR__) . '/includes/auth.php';
require_once dirname(__DIR__) . '/includes/coupon_helper.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed.']);
    exit;
}

$rawInput = file_get_contents('php://input');
$data = json_decode($rawInput, true);
if (!is_array($data)) {
    $data = $_POST;
}

$orderId = (int)($data['order_id'] ?? 0);
$reason = ($data['reason'] ?? 'failed') === 'cancelled' ? 'cancelled' : 'failed';
$pendingOrderId = (int)($_SESSION['pending_order_id'] ?? 0);

if ($orderId <= 0 || $pendingOrderId !== $orderId) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Unauthorized or invalid pending order reference.']);
    exit;
}

try {
    $db = getDBConnection();
    $db->beginTransaction();

    $stmt = $db->prepare("SELECT id, payment_status FROM orders WHERE id = ? LIMIT 1 FOR UPDATE");
    $stmt->execute([$orderId]);
    $order = $stmt->fetch();

    if (!$order) {
        $db->rollBack();
        http_response_code(404);
        echo json_encode(['success' => false, 'message' => 'Order not found.']);
        exit;
    }

    if ($order['payment_status'] !== 'Paid') {
        if ($reason === 'cancelled') {
            $upd = $db->prepare("UPDATE orders SET payment_status = 'Failed', order_status = 'Cancelled', updated_at = NOW() WHERE id = ?");
        } else {
            $upd = $db->prepare("UPDATE orders SET payment_status = 'Failed', updated_at = NOW() WHERE id = ?");
        }
        $upd->execute([$orderId]);
        releaseCouponUsage($db, $orderId);
    }

    $db->commit();
    echo json_encode(['success' => true, 'message' => 'Order status updated and coupon reservation released.']);
} catch (Exception $e) {
    if (isset($db) && $db->inTransaction()) {
        $db->rollBack();
    }
    error_log("Cancel payment error: " . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Internal server error.']);
}
