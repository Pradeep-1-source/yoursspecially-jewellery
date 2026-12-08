<?php
/**
 * YoursSpeciallyJewellery - Admin Discount Coupons Management
 * Full CRUD, Usage Analytics, Status Toggling & Security Validation
 */

$adminPageTitle = 'Discount Coupons';
require_once dirname(__DIR__) . '/config/config.php';
require_once dirname(__DIR__) . '/includes/auth.php';
require_once dirname(__DIR__) . '/includes/coupon_helper.php';

requireAdmin();

$db = getDBConnection();
$errors = [];
$editCoupon = null;

// Fetch coupon for editing if edit_id provided
if (isset($_GET['edit_id'])) {
    $editId = (int)$_GET['edit_id'];
    $stmt = $db->prepare("SELECT * FROM coupons WHERE id = ? LIMIT 1");
    $stmt->execute([$editId]);
    $editCoupon = $stmt->fetch();
    if (!$editCoupon) {
        setFlash('error', 'Selected coupon was not found.');
        header("Location: " . BASE_URL . "admin/coupons.php");
        exit;
    }
}

// Handle POST Actions (Create/Update, Toggle Status, Delete) with strict CSRF protection
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        $errors[] = 'Security token invalid or expired. Please reload the page and try again.';
    } else {
        $action = $_POST['action'] ?? 'save';

        if ($action === 'toggle_status') {
            $couponId = (int)($_POST['coupon_id'] ?? 0);
            $newStatus = (int)($_POST['new_status'] ?? 0) === 1 ? 1 : 0;
            if ($couponId > 0) {
                try {
                    $upd = $db->prepare("UPDATE coupons SET status = ? WHERE id = ?");
                    $upd->execute([$newStatus, $couponId]);
                    setFlash('success', $newStatus === 1 ? 'Coupon activated successfully.' : 'Coupon deactivated successfully.');
                } catch (Exception $e) {
                    error_log("Toggle coupon status error: " . $e->getMessage());
                    setFlash('error', 'Unable to update coupon status.');
                }
            }
            header("Location: " . BASE_URL . "admin/coupons.php");
            exit;
        }

        if ($action === 'delete') {
            $couponId = (int)($_POST['coupon_id'] ?? 0);
            if ($couponId > 0) {
                try {
                    $del = $db->prepare("DELETE FROM coupons WHERE id = ?");
                    $del->execute([$couponId]);
                    setFlash('success', 'Coupon deleted successfully.');
                } catch (Exception $e) {
                    error_log("Delete coupon error: " . $e->getMessage());
                    setFlash('error', 'Unable to delete coupon.');
                }
            }
            header("Location: " . BASE_URL . "admin/coupons.php");
            exit;
        }

        if ($action === 'save') {
            $couponId = (int)($_POST['coupon_id'] ?? 0);
            $code = normalizeCouponCode($_POST['code'] ?? '');
            $description = trim((string)($_POST['description'] ?? ''));
            $discountType = ($_POST['discount_type'] ?? 'percentage') === 'fixed' ? 'fixed' : 'percentage';
            $discountValue = (float)($_POST['discount_value'] ?? 0);
            $minimumOrder = max(0.0, (float)($_POST['minimum_order'] ?? 0));
            $rawMaxDiscount = trim((string)($_POST['maximum_discount'] ?? ''));
            $maximumDiscount = ($discountType === 'percentage' && $rawMaxDiscount !== '' && (float)$rawMaxDiscount > 0)
                ? round((float)$rawMaxDiscount, 2)
                : null;
            $startDate = !empty($_POST['start_date']) ? trim($_POST['start_date']) : null;
            $endDate = !empty($_POST['end_date']) ? trim($_POST['end_date']) : null;
            $rawUsageLimit = trim((string)($_POST['usage_limit'] ?? ''));
            $usageLimit = ($rawUsageLimit !== '') ? (int)$rawUsageLimit : null;
            $rawPerCustomerLimit = trim((string)($_POST['per_customer_limit'] ?? ''));
            $perCustomerLimit = ($rawPerCustomerLimit !== '') ? (int)$rawPerCustomerLimit : null;
            $status = isset($_POST['status']) ? 1 : 0;

            // Validation checks
            if ($code === '') {
                $errors[] = 'Coupon code is required.';
            } elseif (!preg_match('/^[A-Z0-9_-]{2,50}$/', $code)) {
                $errors[] = 'Coupon code must be 2–50 characters using letters, numbers, hyphens, or underscores only.';
            }

            if ($discountValue <= 0) {
                $errors[] = 'Discount value must be greater than 0.';
            } elseif ($discountType === 'percentage' && $discountValue > 100) {
                $errors[] = 'Percentage discount cannot exceed 100%.';
            }

            if ($rawMaxDiscount !== '' && (float)$rawMaxDiscount <= 0 && $discountType === 'percentage') {
                $errors[] = 'Maximum discount amount must be greater than 0, or left blank for no cap.';
            }

            if ($startDate && $endDate && $endDate < $startDate) {
                $errors[] = 'Coupon expiry date cannot be earlier than the start date.';
            }

            if ($usageLimit !== null && $usageLimit < 1) {
                $errors[] = 'Total usage limit must be at least 1, or left blank for unlimited uses.';
            }

            if ($perCustomerLimit !== null && $perCustomerLimit < 1) {
                $errors[] = 'Per-customer usage limit must be at least 1, or left blank for unlimited uses per customer.';
            }

            // Prevent duplicate coupon codes
            if (empty($errors)) {
                $dupStmt = $db->prepare("SELECT id FROM coupons WHERE code = ? AND id != ? LIMIT 1");
                $dupStmt->execute([$code, $couponId]);
                if ($dupStmt->fetch()) {
                    $errors[] = "A coupon with code '{$code}' already exists. Please choose a unique code.";
                }
            }

            if (empty($errors)) {
                try {
                    if ($couponId > 0) {
                        $upd = $db->prepare("UPDATE coupons SET 
                            code = ?,
                            description = ?,
                            discount_type = ?,
                            discount_value = ?,
                            minimum_order = ?,
                            maximum_discount = ?,
                            start_date = ?,
                            end_date = ?,
                            usage_limit = ?,
                            per_customer_limit = ?,
                            status = ?
                            WHERE id = ?");
                        $upd->execute([
                            $code,
                            $description !== '' ? $description : null,
                            $discountType,
                            round($discountValue, 2),
                            round($minimumOrder, 2),
                            $maximumDiscount,
                            $startDate,
                            $endDate,
                            $usageLimit,
                            $perCustomerLimit,
                            $status,
                            $couponId
                        ]);
                        setFlash('success', "Coupon '{$code}' updated successfully!");
                    } else {
                        $ins = $db->prepare("INSERT INTO coupons 
                            (code, description, discount_type, discount_value, minimum_order, maximum_discount, start_date, end_date, usage_limit, per_customer_limit, status) 
                            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                        $ins->execute([
                            $code,
                            $description !== '' ? $description : null,
                            $discountType,
                            round($discountValue, 2),
                            round($minimumOrder, 2),
                            $maximumDiscount,
                            $startDate,
                            $endDate,
                            $usageLimit,
                            $perCustomerLimit,
                            $status
                        ]);
                        setFlash('success', "Coupon '{$code}' created successfully!");
                    }
                    header("Location: " . BASE_URL . "admin/coupons.php");
                    exit;
                } catch (Exception $e) {
                    error_log("Save coupon error: " . $e->getMessage());
                    $errors[] = 'Database error while saving coupon.';
                }
            }
        }
    }
}

require_once __DIR__ . '/includes/header.php';

// Fetch all coupons along with successful usage stats (completed paid orders only)
$today = date('Y-m-d');
$couponsStmt = $db->query("
    SELECT c.*,
           COALESCE(SUM(CASE WHEN cu.status = 'completed' THEN 1 ELSE 0 END), 0) AS completed_uses,
           COALESCE(SUM(CASE WHEN cu.status = 'completed' THEN cu.discount_amount ELSE 0 END), 0) AS total_discount_given
    FROM coupons c
    LEFT JOIN coupon_usages cu ON cu.coupon_id = c.id
    GROUP BY c.id
    ORDER BY c.id DESC
");
$coupons = $couponsStmt->fetchAll();

// Compute Dashboard Summary Metrics
$totalCoupons = count($coupons);
$activeCoupons = 0;
$expiredCoupons = 0;
$totalSuccessfulUses = 0;

foreach ($coupons as $cp) {
    $isExpired = !empty($cp['end_date']) && $cp['end_date'] < $today;
    if ($isExpired) {
        $expiredCoupons++;
    }
    if ((int)$cp['status'] === 1 && !$isExpired) {
        $activeCoupons++;
    }
    $totalSuccessfulUses += (int)$cp['completed_uses'];
}

// Determine form values (preserve submitted values on validation error, else edit row, else defaults)
$formCouponId = $editCoupon ? (int)$editCoupon['id'] : (int)($_POST['coupon_id'] ?? 0);
$formCode = $_POST['code'] ?? ($editCoupon['code'] ?? '');
$formDescription = $_POST['description'] ?? ($editCoupon['description'] ?? '');
$formType = $_POST['discount_type'] ?? ($editCoupon['discount_type'] ?? 'percentage');
$formValue = $_POST['discount_value'] ?? ($editCoupon['discount_value'] ?? '');
$formMinOrder = $_POST['minimum_order'] ?? ($editCoupon['minimum_order'] ?? '0');
$formMaxDiscount = $_POST['maximum_discount'] ?? ($editCoupon['maximum_discount'] ?? '');
$formStartDate = $_POST['start_date'] ?? ($editCoupon['start_date'] ?? '');
$formEndDate = $_POST['end_date'] ?? ($editCoupon['end_date'] ?? '');
$formUsageLimit = $_POST['usage_limit'] ?? ($editCoupon['usage_limit'] ?? '');
$formPerCustomerLimit = $_POST['per_customer_limit'] ?? ($editCoupon['per_customer_limit'] ?? '');
$formStatus = ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save')
    ? isset($_POST['status'])
    : (!isset($editCoupon) || (int)$editCoupon['status'] === 1);
?>

<!-- Coupon KPI Summary Cards -->
<div class="admin-stats-grid" style="margin-bottom: 2rem;">
    <div class="stat-card">
        <div class="stat-icon sales">
            <svg viewBox="0 0 24 24" width="24" height="24" fill="none" stroke="currentColor" stroke-width="2"><path d="M20.59 13.41l-7.17 7.17a2 2 0 0 1-2.83 0L2 12V2h10l8.59 8.59a2 2 0 0 1 0 2.82z"></path><line x1="7" y1="7" x2="7.01" y2="7"></line></svg>
        </div>
        <div class="stat-content">
            <h3><?= $totalCoupons ?></h3>
            <p>Total Coupons</p>
        </div>
    </div>

    <div class="stat-card">
        <div class="stat-icon products">
            <svg viewBox="0 0 24 24" width="24" height="24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="20 6 9 17 4 12"></polyline></svg>
        </div>
        <div class="stat-content">
            <h3><?= $activeCoupons ?></h3>
            <p>Active Coupons</p>
        </div>
    </div>

    <div class="stat-card">
        <div class="stat-icon stock">
            <svg viewBox="0 0 24 24" width="24" height="24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"></circle><polyline points="12 6 12 12 16 14"></polyline></svg>
        </div>
        <div class="stat-content">
            <h3><?= $expiredCoupons ?></h3>
            <p>Expired Coupons</p>
        </div>
    </div>

    <div class="stat-card">
        <div class="stat-icon orders">
            <svg viewBox="0 0 24 24" width="24" height="24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 20V10"></path><path d="M18 20V4"></path><path d="M6 20v-4"></path></svg>
        </div>
        <div class="stat-content">
            <h3><?= $totalSuccessfulUses ?></h3>
            <p>Successful Uses</p>
        </div>
    </div>
</div>

<div class="admin-coupons-layout">
    <!-- Left Card: Create / Edit Coupon Form -->
    <div class="admin-card">
        <div class="admin-card-header">
            <h3><?= $formCouponId > 0 ? 'Edit Coupon' : 'Create Discount Coupon' ?></h3>
            <?php if ($formCouponId > 0): ?>
                <a href="<?= BASE_URL ?>admin/coupons.php" class="btn-admin btn-admin-outline btn-admin-sm">Cancel Edit</a>
            <?php endif; ?>
        </div>
        <div class="admin-card-body">
            <?php if (!empty($errors)): ?>
                <div style="background: #FDF2F2; border: 1px solid #F8B4B4; color: #9B1C1C; padding: 0.9rem; border-radius: 6px; font-size: 0.85rem; margin-bottom: 1.25rem;">
                    <ul style="margin: 0; padding-left: 18px;">
                        <?php foreach ($errors as $err): ?>
                            <li><?= e($err) ?></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>

            <form method="POST" action="<?= BASE_URL ?>admin/coupons.php<?= $formCouponId > 0 ? '?edit_id=' . $formCouponId : '' ?>">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="save">
                <input type="hidden" name="coupon_id" value="<?= $formCouponId ?>">

                <div class="form-group">
                    <label class="form-label" for="couponCode">Coupon Code *</label>
                    <input type="text" id="couponCode" name="code" class="form-control" placeholder="e.g. WELCOME10" value="<?= e($formCode) ?>" style="text-transform: uppercase; font-weight: 700; letter-spacing: 0.8px;" oninput="this.value = this.value.toUpperCase();" required>
                    <small style="color: var(--admin-muted); font-size: 0.76rem;">Automatically converted to uppercase. Letters, numbers, - and _ only.</small>
                </div>

                <div class="form-group">
                    <label class="form-label" for="couponDesc">Coupon Description</label>
                    <input type="text" id="couponDesc" name="description" class="form-control" placeholder="e.g. 10% welcome privilege on first purchase" value="<?= e($formDescription) ?>">
                </div>

                <div class="form-grid-2">
                    <div class="form-group">
                        <label class="form-label" for="discountType">Discount Type *</label>
                        <select id="discountType" name="discount_type" class="form-control" onchange="toggleMaxDiscountField()">
                            <option value="percentage" <?= ($formType === 'percentage') ? 'selected' : '' ?>>Percentage (%)</option>
                            <option value="fixed" <?= ($formType === 'fixed') ? 'selected' : '' ?>>Fixed Amount (₹)</option>
                        </select>
                    </div>

                    <div class="form-group">
                        <label class="form-label" for="discountValue">Discount Value *</label>
                        <input type="number" step="0.01" min="0.01" id="discountValue" name="discount_value" class="form-control" placeholder="e.g. 10 or 500" value="<?= e((string)$formValue) ?>" required>
                    </div>
                </div>

                <div class="form-grid-2">
                    <div class="form-group">
                        <label class="form-label" for="minimumOrder">Minimum Order Amount (₹)</label>
                        <input type="number" step="0.01" min="0" id="minimumOrder" name="minimum_order" class="form-control" placeholder="0.00" value="<?= e((string)$formMinOrder) ?>">
                    </div>

                    <div class="form-group" id="maxDiscountGroup">
                        <label class="form-label" for="maximumDiscount">Max Discount Cap (₹)</label>
                        <input type="number" step="0.01" min="0" id="maximumDiscount" name="maximum_discount" class="form-control" placeholder="No cap" value="<?= e((string)$formMaxDiscount) ?>">
                        <small style="color: var(--admin-muted); font-size: 0.74rem;">For percentage discounts only.</small>
                    </div>
                </div>

                <div class="form-grid-2">
                    <div class="form-group">
                        <label class="form-label" for="startDate">Coupon Start Date</label>
                        <input type="date" id="startDate" name="start_date" class="form-control" value="<?= e((string)$formStartDate) ?>">
                    </div>

                    <div class="form-group">
                        <label class="form-label" for="endDate">Coupon Expiry Date</label>
                        <input type="date" id="endDate" name="end_date" class="form-control" value="<?= e((string)$formEndDate) ?>">
                    </div>
                </div>

                <div class="form-grid-2">
                    <div class="form-group">
                        <label class="form-label" for="usageLimit">Total Usage Limit</label>
                        <input type="number" min="1" id="usageLimit" name="usage_limit" class="form-control" placeholder="Unlimited" value="<?= e((string)$formUsageLimit) ?>">
                    </div>

                    <div class="form-group">
                        <label class="form-label" for="perCustomerLimit">Per-Customer Limit</label>
                        <input type="number" min="1" id="perCustomerLimit" name="per_customer_limit" class="form-control" placeholder="Unlimited" value="<?= e((string)$formPerCustomerLimit) ?>">
                    </div>
                </div>

                <div class="form-group" style="margin-top: 0.5rem; margin-bottom: 1.5rem;">
                    <label style="display: flex; align-items: center; gap: 10px; cursor: pointer;">
                        <input type="checkbox" name="status" value="1" <?= $formStatus ? 'checked' : '' ?> style="width: 18px; height: 18px; accent-color: var(--admin-primary);">
                        <span style="font-weight: 600; color: var(--admin-primary);">Active (Available for customers immediately within dates)</span>
                    </label>
                </div>

                <button type="submit" class="btn-admin btn-admin-primary btn-block" style="padding: 0.85rem; justify-content: center;">
                    <?= $formCouponId > 0 ? 'Update Coupon' : 'Create Discount Coupon' ?>
                </button>
            </form>
        </div>
    </div>

    <!-- Right Card: All Discount Coupons & Usage Stats -->
    <div class="admin-card">
        <div class="admin-card-header">
            <h3>All Coupons (<?= $totalCoupons ?>)</h3>
            <span style="font-size: 0.78rem; color: var(--admin-muted);">Usage counts reflect successful paid orders</span>
        </div>
        <div class="admin-table-responsive">
            <table class="admin-table">
                <thead>
                    <tr>
                        <th>Coupon Code</th>
                        <th>Discount</th>
                        <th>Validity</th>
                        <th>Usage</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($coupons)): ?>
                        <tr>
                            <td colspan="6" style="text-align: center; padding: 3rem; color: var(--admin-muted);">
                                No discount coupons created yet. Use the form to create your first offer.
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($coupons as $c): 
                            $isExpired = !empty($c['end_date']) && $c['end_date'] < $today;
                            $isScheduled = !empty($c['start_date']) && $c['start_date'] > $today;
                            $isActive = (int)$c['status'] === 1;

                            if (!$isActive) {
                                $statusLabel = 'Inactive';
                                $statusClass = 'inactive';
                            } elseif ($isExpired) {
                                $statusLabel = 'Expired';
                                $statusClass = 'expired';
                            } elseif ($isScheduled) {
                                $statusLabel = 'Scheduled';
                                $statusClass = 'scheduled';
                            } else {
                                $statusLabel = 'Active';
                                $statusClass = 'active';
                            }

                            $discountText = ($c['discount_type'] === 'percentage')
                                ? rtrim(rtrim(number_format((float)$c['discount_value'], 2), '0'), '.') . '% OFF'
                                : formatPrice($c['discount_value']) . ' OFF';

                            $usedCount = (int)$c['completed_uses'];
                            $limitText = ($c['usage_limit'] !== null && (int)$c['usage_limit'] > 0)
                                ? $usedCount . ' / ' . (int)$c['usage_limit']
                                : $usedCount . ' / ∞';
                        ?>
                            <tr>
                                <td>
                                    <div style="font-weight: 700; color: var(--admin-primary); letter-spacing: 0.6px; font-family: monospace; font-size: 0.95rem;">
                                        <?= e($c['code']) ?>
                                    </div>
                                    <?php if (!empty($c['description'])): ?>
                                        <div style="font-size: 0.78rem; color: var(--admin-muted); max-width: 210px; margin-top: 2px;">
                                            <?= e($c['description']) ?>
                                        </div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <div style="font-weight: 600; color: var(--admin-primary);"><?= e($discountText) ?></div>
                                    <div style="font-size: 0.75rem; color: var(--admin-muted);">
                                        Min: <?= (float)$c['minimum_order'] > 0 ? formatPrice($c['minimum_order']) : 'None' ?>
                                        <?php if ($c['discount_type'] === 'percentage' && !empty($c['maximum_discount'])): ?>
                                            &bull; Max: <?= formatPrice($c['maximum_discount']) ?>
                                        <?php endif; ?>
                                    </div>
                                </td>
                                <td style="font-size: 0.78rem; color: var(--admin-muted); white-space: nowrap;">
                                    <?php if (empty($c['start_date']) && empty($c['end_date'])): ?>
                                        <span>Always Valid</span>
                                    <?php else: ?>
                                        <div>Start: <?= !empty($c['start_date']) ? date('d M Y', strtotime($c['start_date'])) : 'Immediate' ?></div>
                                        <div>End: <?= !empty($c['end_date']) ? date('d M Y', strtotime($c['end_date'])) : 'No Expiry' ?></div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <div style="font-weight: 600; color: var(--admin-primary);"><?= $limitText ?></div>
                                    <div style="font-size: 0.74rem; color: var(--admin-muted);">
                                        Per client: <?= ($c['per_customer_limit'] !== null && (int)$c['per_customer_limit'] > 0) ? (int)$c['per_customer_limit'] : '∞' ?>
                                    </div>
                                    <?php if ((float)$c['total_discount_given'] > 0): ?>
                                        <div style="font-size: 0.74rem; color: #16A34A; font-weight: 600;">
                                            Saved: <?= formatPrice($c['total_discount_given']) ?>
                                        </div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <span class="badge-status <?= $statusClass ?>"><?= $statusLabel ?></span>
                                </td>
                                <td>
                                    <div style="display: flex; gap: 6px; flex-wrap: wrap; align-items: center;">
                                        <a href="<?= BASE_URL ?>admin/coupons.php?edit_id=<?= (int)$c['id'] ?>" class="btn-admin btn-admin-outline btn-admin-sm">Edit</a>

                                        <form method="POST" action="<?= BASE_URL ?>admin/coupons.php" style="display: inline; margin: 0;">
                                            <?= csrfField() ?>
                                            <input type="hidden" name="action" value="toggle_status">
                                            <input type="hidden" name="coupon_id" value="<?= (int)$c['id'] ?>">
                                            <input type="hidden" name="new_status" value="<?= $isActive ? 0 : 1 ?>">
                                            <button type="submit" class="btn-admin btn-admin-outline btn-admin-sm" style="color: <?= $isActive ? '#B45309' : '#047857' ?>; border-color: <?= $isActive ? '#FCD34D' : '#6EE7B7' ?>;">
                                                <?= $isActive ? 'Deactivate' : 'Activate' ?>
                                            </button>
                                        </form>

                                        <form method="POST" action="<?= BASE_URL ?>admin/coupons.php" style="display: inline; margin: 0;">
                                            <?= csrfField() ?>
                                            <input type="hidden" name="action" value="delete">
                                            <input type="hidden" name="coupon_id" value="<?= (int)$c['id'] ?>">
                                            <button type="submit" class="btn-admin btn-admin-danger btn-admin-sm confirm-delete" data-confirm="Delete coupon <?= e($c['code']) ?>? Existing orders using this coupon will remain intact.">
                                                Delete
                                            </button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<script>
function toggleMaxDiscountField() {
    const typeSelect = document.getElementById('discountType');
    const maxGroup = document.getElementById('maxDiscountGroup');
    const maxInput = document.getElementById('maximumDiscount');
    if (!typeSelect || !maxGroup) return;

    if (typeSelect.value === 'percentage') {
        maxGroup.style.opacity = '1';
        maxInput.disabled = false;
    } else {
        maxGroup.style.opacity = '0.5';
        maxInput.disabled = true;
    }
}
document.addEventListener('DOMContentLoaded', toggleMaxDiscountField);
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
