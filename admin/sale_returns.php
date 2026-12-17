<?php
require_once __DIR__ . '/auth/config.php';
require_once __DIR__ . '/../core/sales_admin.php';
require_admin();
ensure_sales_return_tables($pdo);

$sale_id = filter_var($_GET['sale_id'] ?? null, FILTER_VALIDATE_INT);
if ($sale_id === false || $sale_id === null || $sale_id <= 0) {
    http_response_code(400);
    exit('Invalid invoice ID.');
}
$ledger_phone = is_string($_GET['ledger_phone'] ?? $_POST['ledger_phone'] ?? null)
    ? trim($_GET['ledger_phone'] ?? $_POST['ledger_phone'])
    : '';
$ledger_name = is_string($_GET['ledger_name'] ?? $_POST['ledger_name'] ?? null)
    ? trim($_GET['ledger_name'] ?? $_POST['ledger_name'])
    : '';
$back_url = 'sales_invoices.php';
$back_label = 'Back to invoices';
if ($ledger_phone !== '') {
    $back_url = 'due_ledger.php?phone=' . rawurlencode($ledger_phone);
    $back_label = 'Back to customer khata';
} elseif ($ledger_name !== '') {
    $back_url = 'due_ledger.php?name=' . rawurlencode($ledger_name);
    $back_label = 'Back to customer khata';
}

$csrf_token = $_SESSION['sales_return_csrf'] ?? bin2hex(random_bytes(32));
$_SESSION['sales_return_csrf'] = $csrf_token;
$notice = is_array($_SESSION['sales_return_notice'] ?? null) ? $_SESSION['sales_return_notice'] : null;
unset($_SESSION['sales_return_notice']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $csrf = is_string($_POST['csrf_token'] ?? null) ? $_POST['csrf_token'] : '';
        if (!hash_equals($csrf_token, $csrf)) {
            throw new InvalidArgumentException('Request verification failed. Reload the page and try again.');
        }
        $item_ids = $_POST['sale_item_id'] ?? [];
        $quantities = $_POST['return_quantity'] ?? [];
        $reason = trim((string)($_POST['reason'] ?? ''));
        if (!is_array($item_ids) || !is_array($quantities) || count($item_ids) !== count($quantities) ||
            count($item_ids) > 100 || strlen($reason) > 500) {
            throw new InvalidArgumentException('Select at least one valid invoice line to return.');
        }

        $pdo->beginTransaction();
        $sale_stmt = $pdo->prepare('SELECT * FROM sales WHERE id = :id FOR UPDATE');
        $sale_stmt->execute([':id' => $sale_id]);
        $sale = $sale_stmt->fetch(PDO::FETCH_ASSOC);
        if (!$sale) {
            throw new InvalidArgumentException('Invoice not found.');
        }

        $return_lines = [];
        $seen = [];
        $line_stmt = $pdo->prepare('SELECT * FROM sale_items WHERE id = :id AND sale_id = :sale_id FOR UPDATE');
        $return_sum_stmt = $pdo->prepare('SELECT COALESCE(SUM(quantity), 0) FROM sales_return_items WHERE sale_item_id = :id');
        $product_stmt = $pdo->prepare('SELECT stock FROM products WHERE id = :id FOR UPDATE');
        $stock_restore = $pdo->prepare('UPDATE products SET stock = stock + :quantity, updated_at = :updated_at WHERE id = :id');

        foreach ($item_ids as $index => $item_id_input) {
            $item_id = filter_var($item_id_input, FILTER_VALIDATE_INT);
            $quantity = filter_var($quantities[$index] ?? null, FILTER_VALIDATE_INT);
            if ($item_id === false || $item_id === null || $item_id <= 0 ||
                $quantity === false || $quantity === null || $quantity < 0 || $quantity > 100000) {
                throw new InvalidArgumentException('Return quantities must be valid non-negative integers.');
            }
            if ($quantity === 0) {
                continue;
            }
            if (isset($seen[$item_id])) {
                throw new InvalidArgumentException('An invoice line can only appear once in one return.');
            }
            $seen[$item_id] = true;
            $line_stmt->execute([':id' => $item_id, ':sale_id' => $sale_id]);
            $line = $line_stmt->fetch(PDO::FETCH_ASSOC);
            if (!$line) {
                throw new InvalidArgumentException('An invoice line is not valid for this invoice.');
            }
            $return_sum_stmt->execute([':id' => $item_id]);
            $already_returned = (int)$return_sum_stmt->fetchColumn();
            $remaining = (int)$line['quantity'] - $already_returned;
            if ($quantity > $remaining) {
                throw new InvalidArgumentException('A return quantity exceeds the remaining sold quantity.');
            }

            $stock_before = null;
            if ((int)$line['product_id'] > 0) {
                $product_stmt->execute([':id' => (int)$line['product_id']]);
                $stock_before = $product_stmt->fetchColumn();
                if ($stock_before === false) {
                    throw new InvalidArgumentException('Returned product could not be found.');
                }
            }
            $unit_price = (float)$line['sell_price'];
            $return_lines[] = [
                'sale_item_id' => $item_id,
                'product_id' => (int)$line['product_id'],
                'quantity' => $quantity,
                'unit_price' => $unit_price,
                'line_total' => round($unit_price * $quantity, 2),
                'stock_before' => $stock_before === null ? null : (int)$stock_before,
            ];
        }
        if (!$return_lines) {
            throw new InvalidArgumentException('Enter a return quantity greater than zero.');
        }

        $return_total = round(array_sum(array_column($return_lines, 'line_total')), 2);
        $new_grand_total = max(0.0, round((float)$sale['grand_total'] - $return_total, 2));
        $old_paid = (float)$sale['paid_amount'];
        $new_paid = min($old_paid, $new_grand_total);
        $new_due = max(0.0, round($new_grand_total - $new_paid, 2));
        $refunded_amount = round($old_paid - $new_paid, 2);

        $return_code = 'SRET-' . date('ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));
        $pdo->prepare("
            INSERT INTO sales_returns
                (return_code, sale_id, total_amount, refunded_amount, reason, created_by_admin_id)
            VALUES (:code, :sale, :total, :refunded, :reason, :admin_id)
        ")->execute([
            ':code' => $return_code,
            ':sale' => $sale_id,
            ':total' => $return_total,
            ':refunded' => $refunded_amount,
            ':reason' => $reason !== '' ? $reason : null,
            ':admin_id' => (int)($_SESSION['admin_user_id'] ?? $_SESSION['user_id'] ?? 0),
        ]);
        $return_id = (int)$pdo->lastInsertId();

        $insert_return_item = $pdo->prepare("
            INSERT INTO sales_return_items
                (return_id, sale_item_id, product_id, quantity, unit_price, line_total)
            VALUES (:return, :sale_item, :product, :quantity, :unit_price, :line_total)
        ");
        $movement = $pdo->prepare("
            INSERT INTO inventory_movements
                (product_id, movement_type, quantity, stock_before, stock_after, reference_type,
                 reference_id, note, admin_user_id)
            VALUES (:product, 'sales_return', :quantity, :before, :after, 'sales_return', :reference, :note, :admin_id)
        ");
        $now = date('Y-m-d H:i:s');
        foreach ($return_lines as $line) {
            $insert_return_item->execute([
                ':return' => $return_id,
                ':sale_item' => $line['sale_item_id'],
                ':product' => $line['product_id'],
                ':quantity' => $line['quantity'],
                ':unit_price' => $line['unit_price'],
                ':line_total' => $line['line_total'],
            ]);
            if ($line['product_id'] > 0) {
                $stock_restore->execute([
                    ':quantity' => $line['quantity'],
                    ':updated_at' => $now,
                    ':id' => $line['product_id'],
                ]);
                $stock_after = $line['stock_before'] + $line['quantity'];
                $movement->execute([
                    ':product' => $line['product_id'],
                    ':quantity' => $line['quantity'],
                    ':before' => $line['stock_before'],
                    ':after' => $stock_after,
                    ':reference' => $return_id,
                    ':note' => 'Customer return ' . $return_code,
                    ':admin_id' => (int)($_SESSION['admin_user_id'] ?? $_SESSION['user_id'] ?? 0),
                ]);
            }
        }

        $pdo->prepare("
            UPDATE sales
            SET grand_total = :grand_total, paid_amount = :paid_amount, due_amount = :due_amount
            WHERE id = :id
        ")->execute([
            ':grand_total' => $new_grand_total,
            ':paid_amount' => $new_paid,
            ':due_amount' => $new_due,
            ':id' => $sale_id,
        ]);
        $pdo->commit();
        $_SESSION['sales_return_notice'] = [
            'type' => 'success',
            'message' => 'Return recorded. Stock restored and invoice balance updated.',
        ];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $_SESSION['sales_return_notice'] = ['type' => 'danger', 'message' => $e->getMessage()];
    }
    header('Location: sale_returns.php?sale_id=' . $sale_id .
        ($ledger_phone !== '' ? '&ledger_phone=' . rawurlencode($ledger_phone) : '') .
        ($ledger_name !== '' ? '&ledger_name=' . rawurlencode($ledger_name) : ''));
    exit;
}

$sale_stmt = $pdo->prepare('SELECT * FROM sales WHERE id = :id');
$sale_stmt->execute([':id' => $sale_id]);
$sale = $sale_stmt->fetch(PDO::FETCH_ASSOC);
if (!$sale) {
    http_response_code(404);
    exit('Invoice not found.');
}

$items_stmt = $pdo->prepare('
    SELECT si.*, COALESCE(SUM(sri.quantity), 0) AS returned_quantity
    FROM sale_items si
    LEFT JOIN sales_return_items sri ON sri.sale_item_id = si.id
    WHERE si.sale_id = :id
    GROUP BY si.id
    ORDER BY si.id
');
$items_stmt->execute([':id' => $sale_id]);
$items = $items_stmt->fetchAll(PDO::FETCH_ASSOC);

$returns_stmt = $pdo->prepare("
    SELECT r.*, ri.quantity, ri.line_total, ri.unit_price, si.product_name, si.product_code
    FROM sales_returns r
    JOIN sales_return_items ri ON ri.return_id = r.id
    JOIN sale_items si ON si.id = ri.sale_item_id
    WHERE r.sale_id = :id
    ORDER BY r.created_at DESC, ri.id
");
$returns_stmt->execute([':id' => $sale_id]);
$returns = $returns_stmt->fetchAll(PDO::FETCH_ASSOC);

$page_title = 'Sales Return';
$current_page = 'sales-invoices';
include_once __DIR__ . '/includes/header.php';
?>
<style>
.sales-return-page-scroll {
  flex: 1 1 auto;
  min-height: 0;
  overflow-y: auto;
  overflow-x: hidden;
  padding-bottom: 1rem;
}
</style>
<div class="sales-return-page-scroll">
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 px-2 pt-3 pb-2">
  <div>
    <a class="btn btn-sm btn-outline-secondary mb-2" href="<?= htmlspecialchars($back_url, ENT_QUOTES, 'UTF-8'); ?>"><i class="bi bi-arrow-left"></i> <?= htmlspecialchars($back_label, ENT_QUOTES, 'UTF-8'); ?></a>
    <h1 class="h4 fw-bold mb-1">Sales Return - Invoice <?= htmlspecialchars($sale['invoice_no'], ENT_QUOTES, 'UTF-8'); ?></h1>
    <div class="text-muted"><?= htmlspecialchars($sale['customer_name'], ENT_QUOTES, 'UTF-8'); ?><?= !empty($sale['customer_phone']) ? ' · ' . htmlspecialchars($sale['customer_phone'], ENT_QUOTES, 'UTF-8') : ''; ?></div>
  </div>
</div>
<div class="px-2 pb-3">
  <?php if ($notice): ?>
    <div class="alert alert-<?= htmlspecialchars($notice['type'], ENT_QUOTES, 'UTF-8'); ?> alert-dismissible fade show" role="alert"><?= htmlspecialchars($notice['message'], ENT_QUOTES, 'UTF-8'); ?><button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button></div>
  <?php endif; ?>
  <div class="row g-3 mb-3">
    <div class="col-md-4"><div class="card h-100"><div class="card-body"><div class="small text-muted">Current grand total</div><div class="h5 mb-0">৳<?= number_format((float)$sale['grand_total'], 2); ?></div></div></div></div>
    <div class="col-md-4"><div class="card h-100"><div class="card-body"><div class="small text-muted">Paid</div><div class="h5 text-success mb-0">৳<?= number_format((float)$sale['paid_amount'], 2); ?></div></div></div></div>
    <div class="col-md-4"><div class="card h-100"><div class="card-body"><div class="small text-muted">Due</div><div class="h5 text-danger mb-0">৳<?= number_format((float)$sale['due_amount'], 2); ?></div></div></div></div>
  </div>
  <div class="card shadow-sm mb-3">
    <div class="card-header fw-semibold">Return products</div>
    <div class="card-body">
      <?php $returnable = array_filter($items, static fn(array $item): bool => (int)$item['quantity'] > (int)$item['returned_quantity']); ?>
      <?php if ($returnable): ?>
        <form method="post">
          <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token, ENT_QUOTES, 'UTF-8'); ?>">
          <input type="hidden" name="ledger_phone" value="<?= htmlspecialchars($ledger_phone, ENT_QUOTES, 'UTF-8'); ?>">
          <input type="hidden" name="ledger_name" value="<?= htmlspecialchars($ledger_name, ENT_QUOTES, 'UTF-8'); ?>">
          <div class="table-responsive">
            <table class="table table-sm align-middle">
              <thead><tr><th>Product</th><th>Sold</th><th>Returned</th><th>Unit price</th><th>Return qty</th></tr></thead>
              <tbody>
                <?php foreach ($returnable as $item): ?>
                  <?php $remaining = (int)$item['quantity'] - (int)$item['returned_quantity']; ?>
                  <tr>
                    <td><?= htmlspecialchars($item['product_name'] . ' · ' . $item['product_code'], ENT_QUOTES, 'UTF-8'); ?></td>
                    <td><?= (int)$item['quantity']; ?></td>
                    <td><?= (int)$item['returned_quantity']; ?></td>
                    <td>৳<?= number_format((float)$item['sell_price'], 2); ?></td>
                    <td>
                      <input type="hidden" name="sale_item_id[]" value="<?= (int)$item['id']; ?>">
                      <input class="form-control form-control-sm" type="number" name="return_quantity[]" min="0" max="<?= $remaining; ?>" step="1" value="0" required>
                    </td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
          <label class="form-label" for="returnReason">Return reason (optional)</label>
          <input class="form-control mb-3" id="returnReason" name="reason" maxlength="500">
          <button class="btn btn-danger" type="submit" onclick="return confirm('Record this customer return and restore stock?')"><i class="bi bi-arrow-counterclockwise"></i> Record return</button>
        </form>
      <?php else: ?>
        <div class="text-muted">All sold quantities have already been returned.</div>
      <?php endif; ?>
    </div>
  </div>
  <?php if ($returns): ?>
    <div class="card shadow-sm">
      <div class="card-header fw-semibold">Return history</div>
      <div class="table-responsive">
        <table class="table align-middle mb-0">
          <thead><tr><th>Return</th><th>Product</th><th>Quantity</th><th>Amount</th><th>Refunded</th><th>Reason</th><th>Date</th></tr></thead>
          <tbody>
            <?php foreach ($returns as $return): ?>
              <tr>
                <td><?= htmlspecialchars($return['return_code'], ENT_QUOTES, 'UTF-8'); ?></td>
                <td><?= htmlspecialchars($return['product_name'] . ' · ' . $return['product_code'], ENT_QUOTES, 'UTF-8'); ?></td>
                <td><?= (int)$return['quantity']; ?></td>
                <td>৳<?= number_format((float)$return['line_total'], 2); ?></td>
                <td>৳<?= number_format((float)$return['refunded_amount'], 2); ?></td>
                <td><?= htmlspecialchars($return['reason'] ?? '—', ENT_QUOTES, 'UTF-8'); ?></td>
                <td><?= date('d M Y, h:i A', strtotime($return['created_at'])); ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
  <?php endif; ?>
</div>
</div>
<script>
document.querySelector('form[method="post"]')?.addEventListener('submit', function () {
  this.querySelectorAll('input[name="return_quantity[]"]').forEach(input => {
    if (Number(input.value) === 0) {
      input.disabled = true;
      input.closest('td').querySelector('input[name="sale_item_id[]"]').disabled = true;
    }
  });
});
</script>
<?php include_once __DIR__ . '/includes/footer.php'; ?>
