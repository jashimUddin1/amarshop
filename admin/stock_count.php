<?php
require_once 'auth/config.php';
require_admin();

$page_title = 'Stock Count History';
$current_page = 'products';
$raw_product_id = $_GET['product_id'] ?? null;
$product_id = null;
if ($raw_product_id !== null) {
    if (!is_string($raw_product_id) && !is_int($raw_product_id)) {
        http_response_code(400);
        exit('Invalid product selection.');
    }
    $product_id = filter_var($raw_product_id, FILTER_VALIDATE_INT);
    if ($product_id === false || $product_id <= 0) {
        http_response_code(400);
        exit('Invalid product selection.');
    }
}
$product = null;
$products_stmt = $pdo->query('SELECT id, product_code, name FROM products ORDER BY name ASC, id ASC');
$products = $products_stmt->fetchAll(PDO::FETCH_ASSOC);
$events = [];

if ($product_id !== null) {
    $product_stmt = $pdo->prepare('SELECT id, product_code, name, stock FROM products WHERE id = :id LIMIT 1');
    $product_stmt->execute([':id' => $product_id]);
    $product = $product_stmt->fetch(PDO::FETCH_ASSOC);

    if (!$product) {
        http_response_code(404);
        exit('Product not found.');
    }

    $movement_stmt = $pdo->prepare("
        SELECT m.id, m.created_at, m.product_id, m.movement_type, m.stock_before,
               m.stock_after, m.note, p.name AS product_name, p.product_code,
               au.admin_name AS action_by
        FROM inventory_movements m
        LEFT JOIN products p ON p.id = m.product_id
        LEFT JOIN admin_users au ON au.id = m.admin_user_id
        WHERE m.product_id = :product_id
        ORDER BY m.created_at DESC, m.id DESC
    ");
    $movement_stmt->execute([':product_id' => $product_id]);
    foreach ($movement_stmt->fetchAll(PDO::FETCH_ASSOC) as $movement) {
        $type_labels = [
            'purchase' => 'Purchase received',
            'purchase_return' => 'Purchase return',
            'adjustment' => 'Stock adjustment',
        ];
        $description = $type_labels[$movement['movement_type']] ?? ucwords(str_replace('_', ' ', (string)$movement['movement_type']));
        if (!empty($movement['note'])) {
            $description .= ' - ' . $movement['note'];
        }
        $events[] = [
            'id' => (int)$movement['id'],
            'date' => (string)$movement['created_at'],
            'product_id' => (int)$movement['product_id'],
            'product_name' => (string)($movement['product_name'] ?? ''),
            'product_code' => (string)($movement['product_code'] ?? ''),
            'description' => $description,
            'quantity' => (int)$movement['stock_after'] - (int)$movement['stock_before'],
            'balance' => (int)$movement['stock_after'],
            'action_by' => (string)($movement['action_by'] ?? 'System'),
        ];
    }

    $product_log_stmt = $pdo->prepare("
        SELECT pl.id, pl.action, pl.old, pl.new, pl.action_at, pl.product_id,
               p.name AS product_name, p.product_code, au.admin_name AS action_by
        FROM product_log pl
        LEFT JOIN products p ON p.id = pl.product_id
        LEFT JOIN admin_users au ON au.id = pl.admin_id
        WHERE pl.product_id = :product_id
            AND pl.action IN ('create', 'stock add', 'sells', 'update')
        ORDER BY pl.action_at DESC, pl.id DESC
    ");
    $product_log_stmt->execute([':product_id' => $product_id]);
    foreach ($product_log_stmt->fetchAll(PDO::FETCH_ASSOC) as $log) {
        $old_values = json_decode((string)($log['old'] ?? ''), true);
        $new_values = json_decode((string)($log['new'] ?? ''), true);
        $old_values = is_array($old_values) ? $old_values : [];
        $new_values = is_array($new_values) ? $new_values : [];
        $action = (string)$log['action'];

        $has_before = array_key_exists('stock', $old_values) && is_numeric($old_values['stock']);
        $has_after = array_key_exists('stock', $new_values) && is_numeric($new_values['stock']);
        if ($action === 'create') {
            $quantity = $has_after ? (int)$new_values['stock'] : 0;
            $balance = $has_after ? (int)$new_values['stock'] : null;
            $description = 'Product added';
        } elseif ($has_before && $has_after) {
            $quantity = (int)$new_values['stock'] - (int)$old_values['stock'];
            $balance = (int)$new_values['stock'];
            $description = $action === 'stock add'
                ? 'Stock added'
                : ($action === 'sells' ? 'Sale' : 'Stock updated');
        } else {
            continue;
        }

        $events[] = [
            'id' => (int)$log['id'],
            'date' => (string)$log['action_at'],
            'product_id' => (int)$log['product_id'],
            'product_name' => (string)($log['product_name'] ?? ''),
            'product_code' => (string)($log['product_code'] ?? ''),
            'description' => $description,
            'quantity' => $quantity,
            'balance' => $balance,
            'action_by' => (string)($log['action_by'] ?? 'System'),
        ];
    }

    $sales_stmt = $pdo->prepare("
        SELECT s.id, s.invoice_no, s.created_at, si.product_id, si.quantity,
               p.name AS product_name, p.product_code, au.admin_name AS action_by
        FROM sales s
        INNER JOIN sale_items si ON si.sale_id = s.id
        LEFT JOIN products p ON p.id = si.product_id
        LEFT JOIN admin_users au ON au.id = s.created_by
        WHERE si.product_id = :product_id
            AND NOT EXISTS (
                SELECT 1 FROM inventory_movements m
                WHERE m.product_id = si.product_id
                    AND m.reference_id = s.id
                    AND m.reference_type IN ('sale', 'sales')
            )
        ORDER BY s.created_at DESC, s.id DESC
    ");
    $sales_stmt->execute([':product_id' => $product_id]);
    foreach ($sales_stmt->fetchAll(PDO::FETCH_ASSOC) as $sale) {
        $events[] = [
            'id' => (int)$sale['id'],
            'date' => (string)$sale['created_at'],
            'product_id' => (int)$sale['product_id'],
            'product_name' => (string)($sale['product_name'] ?? ''),
            'product_code' => (string)($sale['product_code'] ?? ''),
            'description' => 'Sale - Invoice ' . $sale['invoice_no'],
            'quantity' => -(int)$sale['quantity'],
            'balance' => null,
            'action_by' => (string)($sale['action_by'] ?? 'System'),
        ];
    }

    $offline_sales_stmt = $pdo->prepare("
        SELECT s.id, s.receipt_no, s.created_at, si.product_id, si.quantity,
               si.product_name, si.product_code, cashier.full_name AS action_by
        FROM offline_pos_sales s
        INNER JOIN offline_pos_sale_items si ON si.sale_id = s.id
        LEFT JOIN offline_pos_users cashier ON cashier.id = s.cashier_id
        WHERE si.product_id = :product_id
        ORDER BY s.created_at DESC, s.id DESC
    ");
    $offline_sales_stmt->execute([':product_id' => $product_id]);
    foreach ($offline_sales_stmt->fetchAll(PDO::FETCH_ASSOC) as $sale) {
        $events[] = [
            'id' => (int)$sale['id'],
            'date' => (string)$sale['created_at'],
            'product_id' => (int)$sale['product_id'],
            'product_name' => (string)$sale['product_name'],
            'product_code' => (string)$sale['product_code'],
            'description' => 'POS Sale - Receipt ' . $sale['receipt_no'],
            'quantity' => -(int)$sale['quantity'],
            'balance' => null,
            'action_by' => (string)($sale['action_by'] ?? 'System'),
        ];
    }

    $orders_stmt = $pdo->prepare("
        SELECT o.id, o.order_number, o.created_at, oi.product_id, oi.quantity,
               p.name AS product_name, p.product_code, u.customar_name AS action_by
        FROM orders o
        INNER JOIN order_items oi ON oi.order_id = o.id
        LEFT JOIN products p ON p.id = oi.product_id
        LEFT JOIN users u ON u.id = o.user_id
        WHERE oi.product_id = :product_id
            AND LOWER(COALESCE(o.order_status, '')) NOT IN ('cancelled', 'canceled')
        ORDER BY o.created_at DESC, o.id DESC
    ");
    $orders_stmt->execute([':product_id' => $product_id]);
    foreach ($orders_stmt->fetchAll(PDO::FETCH_ASSOC) as $order) {
        $events[] = [
            'id' => (int)$order['id'],
            'date' => (string)$order['created_at'],
            'product_id' => (int)$order['product_id'],
            'product_name' => (string)($order['product_name'] ?? ''),
            'product_code' => (string)($order['product_code'] ?? ''),
            'description' => 'Customer sale - Order ' . $order['order_number'],
            'quantity' => -(int)$order['quantity'],
            'balance' => null,
            'action_by' => (string)($order['action_by'] ?? 'Customer'),
        ];
    }

    usort($events, static function (array $left, array $right): int {
        $time_order = strcmp($right['date'], $left['date']);
        return $time_order !== 0 ? $time_order : ($right['id'] <=> $left['id']);
    });

    $running_balance = (int)$product['stock'];
    foreach ($events as &$event) {
        $event['balance'] = $running_balance;
        $running_balance -= (int)$event['quantity'];
    }
    unset($event);
}

include_once 'includes/header.php';
?>

<div class="p-3">
    <div class="d-flex justify-content-between align-items-center gap-2 flex-wrap mb-3">
        <div>
            <h1 class="h4 mb-1">Stock Count History</h1>
            <?php if ($product): ?>
                <div class="text-body-secondary">
                    <?= htmlspecialchars((string)$product['name'], ENT_QUOTES, 'UTF-8'); ?>
                    <span class="ms-1">(<?= htmlspecialchars((string)$product['product_code'], ENT_QUOTES, 'UTF-8'); ?>)</span>
                    <span class="badge text-bg-secondary ms-2">Current stock: <?= (int)$product['stock']; ?></span>
                </div>
            <?php else: ?>
                <p class="text-body-secondary mb-0">Select a product to view its stock movement history.</p>
            <?php endif; ?>
        </div>
        <div class="d-flex gap-2">
            <?php if ($product): ?>
                <form method="get" class="d-flex">
                    <select class="form-select" name="product_id" aria-label="Select product" onchange="this.form.submit()">
                        <?php foreach ($products as $option): ?>
                            <option value="<?= (int)$option['id']; ?>" <?= (int)$option['id'] === (int)$product_id ? 'selected' : ''; ?>>
                                <?= htmlspecialchars((string)$option['name'], ENT_QUOTES, 'UTF-8'); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </form>
            <?php else: ?>
                <form method="get" class="d-flex gap-2">
                    <select class="form-select" name="product_id" required aria-label="Select product">
                        <option value="" selected disabled>Select product</option>
                        <?php foreach ($products as $option): ?>
                            <option value="<?= (int)$option['id']; ?>">
                                <?= htmlspecialchars((string)$option['name'], ENT_QUOTES, 'UTF-8'); ?>
                                (<?= htmlspecialchars((string)$option['product_code'], ENT_QUOTES, 'UTF-8'); ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <button class="btn btn-primary" type="submit">View</button>
                </form>
            <?php endif; ?>
            <a class="btn btn-outline-secondary text-nowrap" href="products.php">
                <i class="bi bi-arrow-left" aria-hidden="true"></i>
                <span class="ms-1">Products</span>
            </a>
        </div>
    </div>

    <?php if ($product): ?>
        <div class="card border-0 shadow-sm">
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead class="table-light">
                        <tr>
                            <th>Date</th>
                            <th>Description</th>
                            <th class="text-end">Quantity</th>
                            <th class="text-end">Balance</th>
                            <th>Action By</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if ($events === []): ?>
                            <tr>
                                <td colspan="5" class="text-center text-body-secondary py-4">No stock history found for this product.</td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($events as $event): ?>
                                <?php $quantity = (int)$event['quantity']; ?>
                                <tr>
                                    <td class="text-nowrap"><?= htmlspecialchars(date('d M Y, h:i A', strtotime($event['date'])), ENT_QUOTES, 'UTF-8'); ?></td>
                                    <td><?= htmlspecialchars((string)$event['description'], ENT_QUOTES, 'UTF-8'); ?></td>
                                    <td class="text-end fw-semibold <?= $quantity >= 0 ? 'text-success' : 'text-danger'; ?>">
                                        <?= $quantity > 0 ? '+' : ''; ?><?= number_format($quantity); ?>
                                    </td>
                                    <td class="text-end"><?= number_format((int)$event['balance']); ?></td>
                                    <td><?= htmlspecialchars((string)$event['action_by'], ENT_QUOTES, 'UTF-8'); ?></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    <?php endif; ?>
</div>

<?php include_once 'includes/footer.php'; ?>
