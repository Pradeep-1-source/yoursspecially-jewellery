<?php
/**
 * YoursSpeciallyJewellery - Server-Side Coupon Validation & Usage Tracking Engine
 * Centralizes all coupon rules, server-side pricing, concurrency locking,
 * and successful-payment usage accounting.
 */

if (!defined('COUPON_RESERVATION_TTL_MINUTES')) {
    define('COUPON_RESERVATION_TTL_MINUTES', 15);
}

/**
 * Normalizes a coupon code (trimmed, uppercase).
 */
function normalizeCouponCode(?string $code): string {
    return strtoupper(trim((string)$code));
}

/**
 * Normalizes a phone number to its last 10 digits for reliable customer matching.
 */
function normalizeCouponPhone(?string $phone): string {
    $digits = preg_replace('/\D/', '', (string)$phone);
    if (strlen($digits) > 10) {
        $digits = substr($digits, -10);
    }
    return $digits;
}

/**
 * Resolves customer identity from current logged-in session and/or supplied checkout fields.
 */
function buildCouponCustomerIdentity(PDO $db, array $overrides = []): array {
    $customerId = isset($overrides['customer_id']) && (int)$overrides['customer_id'] > 0
        ? (int)$overrides['customer_id']
        : (function_exists('currentCustomerId') ? currentCustomerId() : null);

    $email = trim(strtolower((string)($overrides['email'] ?? ($_SESSION['customer_email'] ?? ''))));
    $phone = normalizeCouponPhone($overrides['phone'] ?? '');

    if ($customerId && ($email === '' || $phone === '')) {
        try {
            $stmt = $db->prepare("SELECT email, phone FROM customers WHERE id = ? LIMIT 1");
            $stmt->execute([$customerId]);
            $cust = $stmt->fetch();
            if ($cust) {
                if ($email === '' && !empty($cust['email'])) {
                    $email = trim(strtolower($cust['email']));
                }
                if ($phone === '' && !empty($cust['phone'])) {
                    $phone = normalizeCouponPhone($cust['phone']);
                }
            }
        } catch (Throwable $e) {
            error_log("Coupon customer lookup error: " . $e->getMessage());
        }
    }

    return [
        'customer_id' => $customerId ?: null,
        'email' => $email !== '' ? $email : null,
        'phone' => $phone !== '' ? $phone : null,
    ];
}

/**
 * Counts active coupon usages (completed paid orders + active unexpired reservations).
 */
function countActiveCouponUsages(PDO $db, int $couponId, array $identity = [], bool $perCustomer = false): int {
    $ttl = (int)COUPON_RESERVATION_TTL_MINUTES;
    $sql = "SELECT COUNT(*) FROM coupon_usages 
            WHERE coupon_id = ? 
              AND (status = 'completed' OR (status = 'reserved' AND created_at >= DATE_SUB(NOW(), INTERVAL {$ttl} MINUTE)))";
    $params = [$couponId];

    if ($perCustomer) {
        $orParts = [];
        if (!empty($identity['customer_id'])) {
            $orParts[] = "customer_id = ?";
            $params[] = (int)$identity['customer_id'];
        }
        if (!empty($identity['email'])) {
            $orParts[] = "LOWER(customer_email) = ?";
            $params[] = strtolower(trim($identity['email']));
        }
        if (!empty($identity['phone'])) {
            $orParts[] = "customer_phone = ?";
            $params[] = normalizeCouponPhone($identity['phone']);
        }

        if (empty($orParts)) {
            return 0;
        }
        $sql .= " AND (" . implode(" OR ", $orParts) . ")";
    }

    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    return (int)$stmt->fetchColumn();
}

/**
 * Validates a coupon code on the server against all rules and calculates discount & totals.
 *
 * @param PDO $db
 * @param string $rawCode
 * @param float $subtotal
 * @param array $identity ['customer_id' => ?, 'email' => ?, 'phone' => ?]
 * @param float|null $shippingCharge Optional explicit shipping charge (auto-calculated if null)
 * @param bool $forUpdate Set true inside a transaction to lock the coupon row with FOR UPDATE
 * @return array ['valid' => bool, 'message' => string, ...]
 */
function validateAndComputeCoupon(
    PDO $db,
    string $rawCode,
    float $subtotal,
    array $identity = [],
    ?float $shippingCharge = null,
    bool $forUpdate = false
): array {
    $code = normalizeCouponCode($rawCode);
    if ($code === '') {
        return ['valid' => false, 'message' => 'Please enter a coupon code.'];
    }

    $sql = "SELECT * FROM coupons WHERE code = ? LIMIT 1" . ($forUpdate ? " FOR UPDATE" : "");
    $stmt = $db->prepare($sql);
    $stmt->execute([$code]);
    $coupon = $stmt->fetch();

    if (!$coupon) {
        return ['valid' => false, 'message' => 'Invalid coupon code. Please check the code and try again.'];
    }

    if ((int)$coupon['status'] !== 1) {
        return ['valid' => false, 'message' => 'This coupon is currently inactive.'];
    }

    $today = date('Y-m-d');
    if (!empty($coupon['start_date']) && $coupon['start_date'] > $today) {
        return [
            'valid' => false,
            'message' => 'Coupon ' . $coupon['code'] . ' is not active yet. Valid from ' . date('d M Y', strtotime($coupon['start_date'])) . '.'
        ];
    }

    if (!empty($coupon['end_date']) && $coupon['end_date'] < $today) {
        return [
            'valid' => false,
            'message' => 'Coupon ' . $coupon['code'] . ' expired on ' . date('d M Y', strtotime($coupon['end_date'])) . '.'
        ];
    }

    $minOrder = (float)($coupon['minimum_order'] ?? 0);
    if ($subtotal < $minOrder) {
        return [
            'valid' => false,
            'message' => 'Minimum order amount of ' . formatPrice($minOrder) . ' is required for coupon ' . $coupon['code'] . '.'
        ];
    }

    // Total usage limit check
    if ($coupon['usage_limit'] !== null && (int)$coupon['usage_limit'] > 0) {
        $totalUsed = countActiveCouponUsages($db, (int)$coupon['id'], $identity, false);
        if ($totalUsed >= (int)$coupon['usage_limit']) {
            return [
                'valid' => false,
                'message' => 'Coupon ' . $coupon['code'] . ' has reached its total usage limit.'
            ];
        }
    }

    // Per-customer usage limit check
    if ($coupon['per_customer_limit'] !== null && (int)$coupon['per_customer_limit'] > 0) {
        $custUsed = countActiveCouponUsages($db, (int)$coupon['id'], $identity, true);
        if ($custUsed >= (int)$coupon['per_customer_limit']) {
            return [
                'valid' => false,
                'message' => 'You have already used coupon ' . $coupon['code'] . ' up to the per-customer limit (' . (int)$coupon['per_customer_limit'] . ').'
            ];
        }
    }

    // Compute discount strictly on the server
    if ($coupon['discount_type'] === 'percentage') {
        $discount = round(($subtotal * (float)$coupon['discount_value']) / 100, 2);
        if ($coupon['maximum_discount'] !== null && (float)$coupon['maximum_discount'] > 0 && $discount > (float)$coupon['maximum_discount']) {
            $discount = round((float)$coupon['maximum_discount'], 2);
        }
    } else {
        $discount = round((float)$coupon['discount_value'], 2);
    }

    $discount = min(round($subtotal, 2), max(0.0, $discount));

    if ($shippingCharge === null) {
        $shippingFlat = (float)getSetting('shipping_flat_rate', '99.00');
        $freeThreshold = (float)getSetting('free_shipping_threshold', '999.00');
        $shippingCharge = ($subtotal >= $freeThreshold || $subtotal <= 0) ? 0.0 : $shippingFlat;
    }

    $grandTotal = round(max(0.0, $subtotal - $discount + $shippingCharge), 2);
    if ($subtotal > 0 && $grandTotal < 1.00) {
        return [
            'valid' => false,
            'message' => 'Final payable amount after coupon discount must be at least ₹1.00 for online payment.'
        ];
    }

    return [
        'valid' => true,
        'coupon' => $coupon,
        'coupon_id' => (int)$coupon['id'],
        'code' => $coupon['code'],
        'description' => $coupon['description'] ?? '',
        'discount_type' => $coupon['discount_type'],
        'discount_value' => (float)$coupon['discount_value'],
        'maximum_discount' => $coupon['maximum_discount'] !== null ? (float)$coupon['maximum_discount'] : null,
        'minimum_order' => $minOrder,
        'discount_amount' => $discount,
        'shipping_charge' => $shippingCharge,
        'grand_total' => $grandTotal,
        'message' => 'Coupon ' . $coupon['code'] . ' applied! You save ' . formatPrice($discount) . '.'
    ];
}

/**
 * Reserves a coupon usage slot for a newly created pending online order.
 * Must be called inside the order creation transaction while the coupon row is locked.
 */
function reserveCouponUsage(PDO $db, array $couponResult, int $orderId, array $identity, float $discountAmount): void {
    $stmt = $db->prepare("INSERT INTO coupon_usages 
        (coupon_id, coupon_code, order_id, customer_id, customer_email, customer_phone, discount_amount, status, created_at) 
        VALUES (?, ?, ?, ?, ?, ?, ?, 'reserved', NOW())
        ON DUPLICATE KEY UPDATE 
            coupon_id = VALUES(coupon_id),
            coupon_code = VALUES(coupon_code),
            discount_amount = VALUES(discount_amount),
            status = 'reserved',
            updated_at = NOW()");

    $stmt->execute([
        (int)$couponResult['coupon_id'],
        $couponResult['code'],
        $orderId,
        $identity['customer_id'] ?? null,
        $identity['email'] ?? null,
        $identity['phone'] ?? null,
        round($discountAmount, 2)
    ]);
}

/**
 * Marks a coupon usage as completed once Razorpay payment is verified.
 */
function markCouponUsageCompleted(PDO $db, int $orderId): void {
    try {
        $stmt = $db->prepare("UPDATE coupon_usages SET status = 'completed', updated_at = NOW() WHERE order_id = ?");
        $stmt->execute([$orderId]);
    } catch (Throwable $e) {
        error_log("markCouponUsageCompleted error: " . $e->getMessage());
    }
}

/**
 * Releases a reserved coupon usage if payment failed or checkout was cancelled.
 */
function releaseCouponUsage(PDO $db, int $orderId): void {
    try {
        $stmt = $db->prepare("UPDATE coupon_usages SET status = 'released', updated_at = NOW() WHERE order_id = ? AND status = 'reserved'");
        $stmt->execute([$orderId]);
    } catch (Throwable $e) {
        error_log("releaseCouponUsage error: " . $e->getMessage());
    }
}
