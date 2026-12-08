<?php
/**
 * YoursSpeciallyJewellery - Admin Order Removal Helper
 * Safely deletes an order, its order_items, and coupon_usages inside a transaction,
 * restoring product/variant inventory if stock had been deducted.
 */

function deleteOrderSafely(PDO $db, int $orderId): array {
    if ($orderId <= 0) {
        return ['success' => false, 'message' => 'Invalid order ID.'];
    }

    try {
        $db->beginTransaction();

        $stmt = $db->prepare("SELECT * FROM orders WHERE id = ? LIMIT 1 FOR UPDATE");
        $stmt->execute([$orderId]);
        $order = $stmt->fetch();

        if (!$order) {
            $db->rollBack();
            return ['success' => false, 'message' => 'Order not found.'];
        }

        $stockWasDeducted = (
            ($order['payment_status'] === 'Paid') ||
            ($order['payment_method'] === 'cod' && $order['order_status'] !== 'Cancelled')
        );

        $restoredUnits = 0;
        if ($stockWasDeducted) {
            $itemsStmt = $db->prepare("SELECT product_id, variant_id, quantity FROM order_items WHERE order_id = ?");
            $itemsStmt->execute([$orderId]);
            $items = $itemsStmt->fetchAll();

            foreach ($items as $item) {
                $qty = (int)($item['quantity'] ?? 0);
                if ($qty <= 0) {
                    continue;
                }
                if (!empty($item['variant_id'])) {
                    $updVar = $db->prepare("UPDATE product_variants SET stock = stock + ? WHERE id = ?");
                    $updVar->execute([$qty, $item['variant_id']]);
                }
                if (!empty($item['product_id'])) {
                    $updProd = $db->prepare("UPDATE products SET stock = stock + ? WHERE id = ?");
                    $updProd->execute([$qty, $item['product_id']]);
                }
                $restoredUnits += $qty;
            }
        }

        // Clean up coupon usage & order items explicitly before deleting order
        try {
            $delCu = $db->prepare("DELETE FROM coupon_usages WHERE order_id = ?");
            $delCu->execute([$orderId]);
        } catch (Throwable $e) {}

        $delItems = $db->prepare("DELETE FROM order_items WHERE order_id = ?");
        $delItems->execute([$orderId]);

        $delOrder = $db->prepare("DELETE FROM orders WHERE id = ?");
        $delOrder->execute([$orderId]);

        $db->commit();

        $orderNum = $order['order_number'];
        $msg = "Order {$orderNum} removed successfully.";
        if ($stockWasDeducted && $restoredUnits > 0) {
            $msg .= " Restored {$restoredUnits} stock unit(s).";
        }

        return [
            'success' => true,
            'order_number' => $orderNum,
            'stock_restored' => $stockWasDeducted,
            'message' => $msg
        ];
    } catch (Exception $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        error_log("deleteOrderSafely error: " . $e->getMessage());
        return ['success' => false, 'message' => 'Database error while removing order.'];
    }
}
