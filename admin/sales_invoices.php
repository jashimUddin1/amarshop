<?php
require_once 'auth/config.php';
require_once __DIR__ . '/../core/sales_admin.php';
require_admin();
ensure_sales_return_tables($pdo);

$can_edit_invoices = admin_can_manage_role_permissions((string)($_SESSION['user_role'] ?? ''));
$can_delete_invoices = admin_can_access_tab('delete-invoices');

// Edit invoice details and reconcile tracked product stock atomically.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'edit_sale') {
  if (!$can_edit_invoices) {
    http_response_code(403);
    exit('Only the CEO or MD can edit invoices.');
  }

  $submitted_csrf = $_POST['csrf_token'] ?? '';
  if (!is_string($submitted_csrf) || !hash_equals(csrf_token(), $submitted_csrf)) {
    http_response_code(400);
    exit('Invalid request token.');
  }

  try {
    $sale_id = (int)($_POST['sale_id'] ?? 0);
    $item_ids = $_POST['item_id'] ?? [];
    $quantities = $_POST['item_quantity'] ?? [];
    $sell_prices = $_POST['item_sell_price'] ?? [];
    $item_names = $_POST['item_name'] ?? [];
    $item_codes = $_POST['item_code'] ?? [];
    $discount_amount = max(0, (int)round((float)($_POST['discount_amount'] ?? 0)));
    $customer_name = trim((string)($_POST['customer_name'] ?? ''));
    $customer_phone = trim((string)($_POST['customer_phone'] ?? ''));
    $note = trim((string)($_POST['note'] ?? ''));
    $invoice_date = trim((string)($_POST['invoice_date'] ?? ''));
    $date_parts = explode('-', $invoice_date);
    if (count($date_parts) !== 3 || !checkdate((int)$date_parts[1], (int)$date_parts[2], (int)$date_parts[0])) {
      throw new RuntimeException('Please select a valid invoice date.');
    }

    if (
      $sale_id <= 0 || !is_array($item_ids) || !is_array($quantities) ||
      !is_array($sell_prices) || !is_array($item_names) || !is_array($item_codes)
    ) {
      throw new RuntimeException('Invalid invoice details.');
    }

    $pdo->beginTransaction();
    $sale_lock = $pdo->prepare('SELECT id, paid_amount, created_at FROM sales WHERE id = :id FOR UPDATE');
    $sale_lock->execute([':id' => $sale_id]);
    $sale = $sale_lock->fetch(PDO::FETCH_ASSOC);
    if (!$sale) {
      throw new RuntimeException('Invoice not found.');
    }
    $created_at = $invoice_date . ' ' . date('H:i:s', strtotime((string)$sale['created_at']));

    $old_items_stmt = $pdo->prepare('SELECT * FROM sale_items WHERE sale_id = :sale_id ORDER BY id FOR UPDATE');
    $old_items_stmt->execute([':sale_id' => $sale_id]);
    $old_items = [];
    $product_ids = [];
    foreach ($old_items_stmt->fetchAll(PDO::FETCH_ASSOC) as $old_item) {
      $old_items[(int)$old_item['id']] = $old_item;
      if ((int)$old_item['product_id'] > 0) {
        $product_ids[] = (int)$old_item['product_id'];
      }
    }
    $returned_quantities = [];
    $returned_items_stmt = $pdo->prepare("
      SELECT sri.sale_item_id, sri.quantity
      FROM sales_return_items sri
      JOIN sales_returns sr ON sr.id = sri.return_id
      WHERE sr.sale_id = :sale_id
      ORDER BY sri.id
      FOR UPDATE
    ");
    $returned_items_stmt->execute([':sale_id' => $sale_id]);
    foreach ($returned_items_stmt->fetchAll(PDO::FETCH_ASSOC) as $returned_item) {
      $returned_item_id = (int)$returned_item['sale_item_id'];
      $returned_quantities[$returned_item_id] = ($returned_quantities[$returned_item_id] ?? 0) + (int)$returned_item['quantity'];
    }
    $return_total_stmt = $pdo->prepare('SELECT COALESCE(SUM(total_amount), 0) FROM sales_returns WHERE sale_id = :sale_id');
    $return_total_stmt->execute([':sale_id' => $sale_id]);
    $return_total = (int)round((float)$return_total_stmt->fetchColumn());

    $locked_products = [];
    $product_ids = array_values(array_unique($product_ids));
    sort($product_ids, SORT_NUMERIC);
    if ($product_ids) {
      $product_placeholders = implode(',', array_fill(0, count($product_ids), '?'));
      $product_lock = $pdo->prepare("SELECT id, stock FROM products WHERE id IN ({$product_placeholders}) ORDER BY id FOR UPDATE");
      $product_lock->execute($product_ids);
      foreach ($product_lock->fetchAll(PDO::FETCH_ASSOC) as $product) {
        $locked_products[(int)$product['id']] = (int)$product['stock'];
      }

      $restore_stock = $pdo->prepare('UPDATE products SET stock = stock + :quantity WHERE id = :id');
      foreach ($old_items as $old_item) {
        $product_id = (int)$old_item['product_id'];
        if ($product_id > 0 && array_key_exists($product_id, $locked_products)) {
          $restore_stock->execute([
            ':quantity' => (int)$old_item['quantity'],
            ':id' => $product_id,
          ]);
          $locked_products[$product_id] += (int)$old_item['quantity'];
        }
      }
    }

    $prepared_items = [];
    $sub_total = 0;
    $new_paid_amount = filter_var($_POST['paid_amount'] ?? null, FILTER_VALIDATE_FLOAT);
    if ($new_paid_amount === false || $new_paid_amount < 0 || $new_paid_amount > 9999999999) {
      throw new RuntimeException('Enter a valid paid amount.');
    }
    $new_paid_amount = (int)round((float)$new_paid_amount);
    $collected_payments_stmt = $pdo->prepare('SELECT COALESCE(SUM(paid_amount), 0) FROM due_payments WHERE sale_id = :sale_id');
    $collected_payments_stmt->execute([':sale_id' => $sale_id]);
    $collected_due_payments = (int)round((float)$collected_payments_stmt->fetchColumn());
    if ($new_paid_amount < $collected_due_payments) {
      throw new RuntimeException('Paid amount cannot be less than the due payments already recorded.');
    }
    $submitted_item_ids = [];
    foreach ($item_ids as $index => $item_id_raw) {
      $item_id = (int)$item_id_raw;
      if ($item_id > 0) {
        if (isset($submitted_item_ids[$item_id])) {
          throw new RuntimeException('An invoice item was submitted more than once.');
        }
        $submitted_item_ids[$item_id] = true;
      }
      $quantity = (int)($quantities[$index] ?? 0);
      $sell_price = (int)round((float)($sell_prices[$index] ?? -1));
      if ($quantity <= 0 || $sell_price < 0) {
        throw new RuntimeException('Each invoice item needs a positive quantity and a non-negative price.');
      }

      if ($item_id === 0) {
        $product_name = trim((string)($item_names[$index] ?? ''));
        $product_code = trim((string)($item_codes[$index] ?? '')) ?: 'CUSTOM';
        $purchase_price = 0;
        $product_id = 0;
      } else {
        if (!isset($old_items[$item_id])) {
          throw new RuntimeException('An invoice item does not belong to this invoice.');
        }
        $old_item = $old_items[$item_id];
        $product_id = (int)$old_item['product_id'];
        $product_name = (string)$old_item['product_name'];
        $product_code = (string)$old_item['product_code'];
        $purchase_price = (int)round((float)$old_item['purchase_price']);
        if ($product_id > 0 && !array_key_exists($product_id, $locked_products)) {
          $product_id = 0;
        }
        $returned_quantity = (int)($returned_quantities[$item_id] ?? 0);
        if ($returned_quantity > 0) {
          if ($quantity < $returned_quantity) {
            throw new RuntimeException('An item quantity cannot be less than the quantity already returned.');
          }
          if (
            trim((string)($item_names[$index] ?? '')) !== $product_name ||
            trim((string)($item_codes[$index] ?? '')) !== $product_code
          ) {
            throw new RuntimeException('An item with a recorded return cannot have its product name or code changed.');
          }
        }
      }

      if ($product_name === '') {
        throw new RuntimeException('Item name cannot be empty.');
      }
      $line_total = $sell_price * $quantity;
      $sub_total += $line_total;
      $prepared_items[] = [
        'id' => $item_id,
        'product_id' => $product_id,
        'product_code' => $product_code,
        'product_name' => $product_name,
        'purchase_price' => $purchase_price,
        'sell_price' => $sell_price,
        'quantity' => $quantity,
        'total_price' => $line_total,
      ];
    }

    if (!$prepared_items) {
      throw new RuntimeException('An invoice must contain at least one item.');
    }
    foreach ($returned_quantities as $returned_item_id => $returned_quantity) {
      if (!isset($submitted_item_ids[$returned_item_id])) {
        throw new RuntimeException('An item with a recorded return cannot be removed from the invoice.');
      }
    }
    if ($discount_amount > $sub_total) {
      throw new RuntimeException('Discount cannot exceed the subtotal.');
    }
    $grand_total = max(0, $sub_total - $discount_amount - $return_total);
    if ($new_paid_amount > $grand_total) {
      throw new RuntimeException('Paid amount cannot exceed the edited invoice total.');
    }
    $due_amount = $grand_total - $new_paid_amount;
    if ($due_amount > 0 && ($customer_name === '' || strcasecmp($customer_name, 'Walk-in Customer') === 0)) {
      throw new RuntimeException('A customer name is required when the edited invoice has a due balance.');
    }
    if ($customer_name === '') {
      $customer_name = 'Walk-in Customer';
    }

    $deduct_stock = $pdo->prepare('UPDATE products SET stock = stock - :deduct_quantity, updated_at = :updated_at WHERE id = :id AND stock >= :available_quantity');
    foreach ($prepared_items as $item) {
      $product_id = (int)$item['product_id'];
      if ($product_id <= 0) {
        continue;
      }
      if ($item['quantity'] > $locked_products[$product_id]) {
        throw new RuntimeException("Insufficient stock for '{$item['product_name']}'. Available: {$locked_products[$product_id]}, requested: {$item['quantity']}.");
      }
      $deduct_stock->execute([
        ':deduct_quantity' => $item['quantity'],
        ':updated_at' => date('Y-m-d H:i:s'),
        ':id' => $product_id,
        ':available_quantity' => $item['quantity'],
      ]);
      $locked_products[$product_id] -= $item['quantity'];
    }

    $update_item = $pdo->prepare('
            UPDATE sale_items
            SET product_id = :product_id, product_code = :product_code, product_name = :product_name,
                purchase_price = :purchase_price, sell_price = :sell_price, quantity = :quantity,
                total_price = :total_price
            WHERE id = :id AND sale_id = :sale_id
        ');
    $insert_item = $pdo->prepare('
            INSERT INTO sale_items (sale_id, product_id, product_code, product_name, purchase_price, sell_price, quantity, total_price)
            VALUES (:sale_id, :product_id, :product_code, :product_name, :purchase_price, :sell_price, :quantity, :total_price)
        ');
    $delete_item = $pdo->prepare('DELETE FROM sale_items WHERE id = :id AND sale_id = :sale_id');
    foreach ($old_items as $old_item_id => $old_item) {
      if (!isset($submitted_item_ids[$old_item_id])) {
        $delete_item->execute([':id' => $old_item_id, ':sale_id' => $sale_id]);
      }
    }
    foreach ($prepared_items as $item) {
      $item_values = [
        ':product_id' => $item['product_id'],
        ':product_code' => $item['product_code'],
        ':product_name' => $item['product_name'],
        ':purchase_price' => $item['purchase_price'],
        ':sell_price' => $item['sell_price'],
        ':quantity' => $item['quantity'],
        ':total_price' => $item['total_price'],
      ];
      if ($item['id'] > 0) {
        $update_item->execute($item_values + [
          ':id' => $item['id'],
          ':sale_id' => $sale_id,
        ]);
      } else {
        $insert_item->execute([':sale_id' => $sale_id] + $item_values);
      }
    }

    $update_sale = $pdo->prepare('
            UPDATE sales
            SET customer_name = :customer_name, customer_phone = :customer_phone,
                sub_total = :sub_total, discount_amount = :discount_amount, created_at = :created_at,
                grand_total = :grand_total, paid_amount = :paid_amount, due_amount = :due_amount, note = :note
            WHERE id = :id
        ');
    $update_sale->execute([
      ':customer_name' => $customer_name,
      ':customer_phone' => $customer_phone,
      ':sub_total' => $sub_total,
      ':discount_amount' => $discount_amount,
      ':created_at' => $created_at,
      ':grand_total' => $grand_total,
      ':paid_amount' => $new_paid_amount,
      ':due_amount' => $due_amount,
      ':note' => $note,
      ':id' => $sale_id,
    ]);

    $pdo->commit();
    $_SESSION['success'] = 'Invoice updated successfully.';
    header('Location: sales_invoices.php');
    exit;
  } catch (Throwable $e) {
    if ($pdo->inTransaction()) {
      $pdo->rollBack();
    }
    $_SESSION['error'] = $e->getMessage();
    header('Location: sales_invoices.php');
    exit;
  }
}

// Handle Cancel/Delete Sale (Restores Stock)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'delete_sale') {
  if (!$can_delete_invoices) {
    http_response_code(403);
    exit('You do not have permission to delete invoices.');
  }

  $submitted_csrf = $_POST['csrf_token'] ?? '';
  if (!is_string($submitted_csrf) || !hash_equals(csrf_token(), $submitted_csrf)) {
    http_response_code(400);
    exit('Invalid request token.');
  }

  try {
    $sale_id = (int)($_POST['sale_id'] ?? 0);
    if ($sale_id <= 0) {
      throw new RuntimeException("Invalid sale ID.");
    }

    $pdo->beginTransaction();

    $return_check = $pdo->prepare('SELECT COUNT(*) FROM sales_returns WHERE sale_id = :id');
    $return_check->execute([':id' => $sale_id]);
    if ((int)$return_check->fetchColumn() > 0) {
      throw new RuntimeException('This invoice cannot be deleted because it has sales returns.');
    }

    $items_stmt = $pdo->prepare("SELECT product_id, quantity FROM sale_items WHERE sale_id = :sale_id");
    $items_stmt->execute(['sale_id' => $sale_id]);
    $sale_items = $items_stmt->fetchAll(PDO::FETCH_ASSOC);

    $restore_stmt = $pdo->prepare("UPDATE products SET stock = stock + :qty WHERE id = :id");
    foreach ($sale_items as $si) {
      $restore_stmt->execute([
        'qty' => (int)$si['quantity'],
        'id'  => (int)$si['product_id'],
      ]);
    }

    $del_stmt = $pdo->prepare("DELETE FROM sales WHERE id = :id");
    $del_stmt->execute(['id' => $sale_id]);

    $pdo->commit();
    $_SESSION['success'] = "Invoice deleted and product stock restored successfully.";
    header("Location: sales_invoices.php");
    exit;
  } catch (Throwable $e) {
    if ($pdo->inTransaction()) {
      $pdo->rollBack();
    }
    $_SESSION['error'] = $e->getMessage();
    header("Location: sales_invoices.php");
    exit;
  }
}

$page_title = "Sales Invoices";
$current_page = "sales-invoices";

$filter_date = trim($_GET['date'] ?? '');
$requested_invoice_no = is_string($_GET['invoice_no'] ?? null) ? trim($_GET['invoice_no']) : '';

$where_sql = "";
$params = [];
if ($requested_invoice_no !== '') {
  $where_sql = "WHERE s.invoice_no = :invoice_no";
  $params['invoice_no'] = $requested_invoice_no;
} elseif ($filter_date !== '') {
  $where_sql = "WHERE DATE(s.created_at) = :filter_date";
  $params['filter_date'] = $filter_date;
}

$sales_stmt = $pdo->prepare("
    SELECT 
        s.*,
        COALESCE(SUM(si.quantity), 0) AS total_qty,
        COALESCE(SUM(CASE WHEN si.product_id > 0 THEN (si.sell_price - si.purchase_price) * si.quantity ELSE 0 END), 0) - s.discount_amount AS net_profit,
        GROUP_CONCAT(CONCAT(si.product_name, ' (', si.quantity, ')') SEPARATOR ', ') AS items_summary,
        COALESCE((SELECT SUM(sr.total_amount) FROM sales_returns sr WHERE sr.sale_id = s.id), 0) AS returned_amount
    FROM sales s
    LEFT JOIN sale_items si ON si.sale_id = s.id
    {$where_sql}
    GROUP BY s.id
    ORDER BY s.created_at DESC, s.id DESC
");
$sales_stmt->execute($params);
$sales_list = $sales_stmt->fetchAll(PDO::FETCH_ASSOC);

$sale_items_map = [];
$sale_returns_map = [];
if (!empty($sales_list)) {
  $sale_ids = array_column($sales_list, 'id');
  $placeholders = implode(',', array_fill(0, count($sale_ids), '?'));
  $items_q = $pdo->prepare("SELECT * FROM sale_items WHERE sale_id IN ({$placeholders}) ORDER BY id ASC");
  $items_q->execute($sale_ids);
  foreach ($items_q->fetchAll(PDO::FETCH_ASSOC) as $item) {
    $sale_items_map[(int)$item['sale_id']][] = $item;
  }

  $returns_q = $pdo->prepare("
    SELECT sr.id AS return_id, sr.sale_id, sr.return_code, sr.created_at, sr.total_amount,
      sri.sale_item_id,
        sri.quantity, sri.unit_price, sri.line_total, si.product_code, si.product_name
    FROM sales_returns sr
    JOIN sales_return_items sri ON sri.return_id = sr.id
    JOIN sale_items si ON si.id = sri.sale_item_id
    WHERE sr.sale_id IN ({$placeholders})
    ORDER BY sr.created_at, sr.id, sri.id
  ");
  $returns_q->execute($sale_ids);
  foreach ($returns_q->fetchAll(PDO::FETCH_ASSOC) as $return_item) {
    $sale_id = (int)$return_item['sale_id'];
    $return_id = (int)$return_item['return_id'];
    if (!isset($sale_returns_map[$sale_id][$return_id])) {
      $sale_returns_map[$sale_id][$return_id] = [
        'return_code' => (string)$return_item['return_code'],
        'date' => date('d M Y, h:i A', strtotime((string)$return_item['created_at'])),
        'total_amount' => (int)round((float)$return_item['total_amount']),
        'items' => [],
      ];
    }
    $sale_returns_map[$sale_id][$return_id]['items'][] = [
      'sale_item_id' => (int)$return_item['sale_item_id'],
      'product_code' => (string)$return_item['product_code'],
      'product_name' => (string)$return_item['product_name'],
      'quantity' => (int)$return_item['quantity'],
      'unit_price' => (int)round((float)$return_item['unit_price']),
      'line_total' => (int)round((float)$return_item['line_total']),
    ];
  }
}

$total_qty_sum = 0;
$total_sales_sum = 0;
$total_paid_sum = 0;
$total_due_sum = 0;
$total_profit_sum = 0;
$invoice_csrf_token = csrf_token();

foreach ($sales_list as $s) {
  $total_qty_sum    += (int)$s['total_qty'];
  $total_sales_sum  += (int)round((float)$s['grand_total']);
  $total_paid_sum   += (int)round((float)$s['paid_amount']);
  $total_due_sum    += (int)round((float)$s['due_amount']);
  $total_profit_sum += (int)round((float)$s['net_profit']);
}

include_once 'includes/header.php';
?>

<style>
  .invoices-page-scroll-container {
    height: calc(100vh - 75px);
    overflow-y: auto;
    overflow-x: hidden;
    padding-bottom: 80px;
  }

  .invoice-table:not(.show-date-column) [data-column="date"],
  .invoice-table:not(.show-time-column) [data-column="time"],
  .invoice-table:not(.show-profit-column) [data-column="profit"] {
    display: none;
  }

  .invoice-items-full {
    max-height: 8rem;
    min-width: 12rem;
    overflow-y: auto;
  }

  #editInvoiceForm {
    display: flex;
    flex: 1 1 auto;
    flex-direction: column;
    min-height: 0;
  }

  #editInvoiceForm .modal-body {
    min-height: 0;
    overflow-y: auto;
  }

  @media print {
    body * {
      visibility: hidden;
    }

    #printableInvoiceArea,
    #printableInvoiceArea * {
      visibility: visible;
    }

    #printableInvoiceArea {
      position: fixed;
      left: 0;
      top: 0;
      width: 100%;
      background: #fff !important;
      color: #000 !important;
      padding: 20px;
    }

    .no-print {
      display: none !important;
    }
  }
</style>

<div class="invoices-page-scroll-container px-2">
  <div class="my-3">

    <!-- Filter & Search Bar -->
    <div class="card border-0 shadow-sm mb-3">
      <div class="card-body py-3">
        <div class="row g-2 align-items-center">
          <div class="col-12 col-lg-6">
            <div class="row g-2">
              <div class="col-12 col-md-8">
                <input
                  type="search"
                  id="invoiceSearchInput"
                  class="form-control"
                  placeholder="Search invoice, customer, phone, item..."
                  oninput="filterInvoiceRows()">
              </div>
              <div class="col-12 col-md-4">
                <form method="GET" action="sales_invoices.php">
                  <input type="date" name="date" class="form-control" value="<?= htmlspecialchars($filter_date, ENT_QUOTES, 'UTF-8'); ?>" aria-label="Filter invoices by date" onchange="this.form.submit()">
                </form>
              </div>
            </div>
          </div>
          <div class="col-12 col-lg-6">
            <div class="d-flex justify-content-lg-end align-items-center gap-2">
              <span class="badge bg-primary fs-6">Invoices: <span id="invoiceCount"><?= count($sales_list); ?></span></span>
                <div class="dropdown" data-bs-auto-close="outside">
                  <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-toggle="dropdown" aria-expanded="false">
                    <i class="bi bi-layout-three-columns me-1"></i> Columns
                  </button>
                  <ul class="dropdown-menu dropdown-menu-end">
                    <li>
                      <label class="dropdown-item d-flex align-items-center gap-2" for="invoiceColumnDate">
                        <input class="form-check-input m-0 invoice-column-toggle" type="checkbox" id="invoiceColumnDate" data-invoice-column-toggle="date">
                        Date
                      </label>
                    </li>
                    <li>
                      <label class="dropdown-item d-flex align-items-center gap-2" for="invoiceColumnTime">
                        <input class="form-check-input m-0 invoice-column-toggle" type="checkbox" id="invoiceColumnTime" data-invoice-column-toggle="time">
                        Time
                      </label>
                    </li>
                    <li>
                      <label class="dropdown-item d-flex align-items-center gap-2" for="invoiceColumnProfit">
                        <input class="form-check-input m-0 invoice-column-toggle" type="checkbox" id="invoiceColumnProfit" data-invoice-column-toggle="profit">
                        <i class="bi bi-cash-stack"></i> Profit
                      </label>
                    </li>
                  </ul>
                </div>
            </div>
          </div>

        </div>

      </div>
    </div>
  </div>

  <!-- Alerts -->
  <?php if (isset($_SESSION['success'])): ?>
    <div class="alert alert-success alert-dismissible fade show" role="alert">
      <?= htmlspecialchars($_SESSION['success']);
      unset($_SESSION['success']); ?>
      <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
    </div>
  <?php endif; ?>

  <?php if (isset($_SESSION['error'])): ?>
    <div class="alert alert-danger alert-dismissible fade show" role="alert">
      <?= htmlspecialchars($_SESSION['error']);
      unset($_SESSION['error']); ?>
      <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
    </div>
  <?php endif; ?>

  <!-- Invoices Table -->
  <div class="card border-0 shadow-sm">
    <div class="card-body p-0">
      <div class="table-responsive">
        <table class="table table-hover align-middle mb-0 invoice-table" id="invoiceTable">
          <thead class="table-success">
            <tr>
              <th>In. No</th>
              <th data-column="date">Date</th>
              <th data-column="time">Time</th>
              <th>Customer</th>
              <th class="text-center">Items</th>
              <th class="text-end">Total</th>
              <th class="text-end">Paid</th>
              <th class="text-end">Due</th>
              <th class="text-end" data-column="profit">Profit</th>
              <th class="text-end">Action</th>
            </tr>
          </thead>
          <tbody>
            <?php if (!empty($sales_list)): ?>
              <?php foreach ($sales_list as $sale): ?>
                <?php
                $sid         = (int)$sale['id'];
                $gt          = (int)round((float)$sale['grand_total']);
                $paid        = (int)round((float)$sale['paid_amount']);
                $due         = (int)round((float)$sale['due_amount']);
                $profit      = (int)round((float)$sale['net_profit']);
                $invoice_items = $sale_items_map[$sid] ?? [];
                $invoice_returns = array_values($sale_returns_map[$sid] ?? []);
                $return_amount = (int)round((float)$sale['returned_amount']);
                $search_data = strtolower(implode(' ', [
                  $sale['invoice_no'],
                  $sale['customer_name'],
                  $sale['customer_phone'] ?? '',
                  $sale['items_summary'] ?? '',
                  $sale['note'] ?? ''
                ]));
                $invoice_items_payload = htmlspecialchars(json_encode(array_map(static function (array $item): array {
                  return ['name' => (string)$item['product_name'], 'quantity' => (int)$item['quantity']];
                }, $invoice_items)), ENT_QUOTES, 'UTF-8');
                $invoice_returns_payload = htmlspecialchars(json_encode($invoice_returns), ENT_QUOTES, 'UTF-8');
                $invoice_payload = htmlspecialchars(json_encode([
                  'id'              => $sid,
                  'invoice_no'      => $sale['invoice_no'],
                  'date'            => date('d M Y, h:i A', strtotime($sale['created_at'])),
                  'invoice_date'    => date('Y-m-d', strtotime($sale['created_at'])),
                  'customer_name'   => $sale['customer_name'],
                  'customer_phone'  => $sale['customer_phone'] ?? '',
                  'note'            => $sale['note'] ?? '',
                  'sub_total'       => number_format((int)round((float)$sale['sub_total']), 0),
                  'discount_amount' => number_format((int)round((float)$sale['discount_amount']), 0),
                  'grand_total'     => number_format($gt, 0),
                  'return_amount'   => $return_amount,
                  'paid_amount'     => number_format($paid, 0),
                  'due_amount'      => number_format($due, 0),
                  'items'           => array_map(static function (array $item): array {
                    return [
                      'id' => (int)$item['id'],
                      'product_id' => (int)$item['product_id'],
                      'product_code' => (string)$item['product_code'],
                      'product_name' => (string)$item['product_name'],
                      'purchase_price' => (int)round((float)$item['purchase_price']),
                      'sell_price' => (int)round((float)$item['sell_price']),
                      'quantity' => (int)$item['quantity'],
                      'total_price' => (int)round((float)$item['total_price']),
                    ];
                  }, $sale_items_map[$sid] ?? []),
                  'returns'         => $invoice_returns,
                ]), ENT_QUOTES, 'UTF-8');
                ?>
                <tr class="invoice-row" data-invoice-no="<?= htmlspecialchars((string)$sale['invoice_no'], ENT_QUOTES, 'UTF-8'); ?>" data-search="<?= htmlspecialchars($search_data, ENT_QUOTES); ?>">
                  <td class="fw-semibold text-primary"><?= htmlspecialchars($sale['invoice_no']); ?></td>
                  <td class="small text-nowrap" data-column="date"><?= date('d M Y', strtotime($sale['created_at'])); ?></td>
                  <td class="small text-nowrap" data-column="time"><?= date('h:i A', strtotime($sale['created_at'])); ?></td>
                  <td>
                    <div class="fw-semibold"><?= htmlspecialchars($sale['customer_name']); ?></div>
                    <?php if (!empty($sale['customer_phone'])): ?>
                      <small class="text-muted"><?= htmlspecialchars($sale['customer_phone']); ?></small>
                    <?php endif; ?>
                  </td>
                  <td class="text-center">
                    <?php if (!empty($invoice_items)): ?>
                      <button type="button" class="btn btn-sm p-0" onclick="openInvoiceItemsModal(this)" data-items="<?= $invoice_items_payload; ?>" data-returns="<?= $invoice_returns_payload; ?>" aria-label="Show items for invoice <?= htmlspecialchars($sale['invoice_no'], ENT_QUOTES, 'UTF-8'); ?>" title="Show invoice items">
                        <span class="badge bg-secondary">
                          <?= (int)$sale['total_qty']; ?>
                        </span>
                      </button>
                    <?php else: ?>
                      <span class="badge bg-secondary"><?= (int)$sale['total_qty']; ?></span>
                    <?php endif; ?>
                  </td>
                  <td class="text-end fw-bold"><?= number_format($gt, 0); ?></td>
                  <td class="text-end text-success fw-semibold"><?= number_format($paid, 0); ?></td>
                  <td class="text-end fw-bold <?= $due > 0 ? 'text-danger' : 'text-muted'; ?>">
                    <?= number_format($due, 0); ?>
                  </td>
                  <td class="text-end fw-semibold" data-column="profit"><?= number_format($profit, 0); ?></td>
                  <td class="text-end text-nowrap">
                    <button
                      type="button"
                      class="btn btn-sm btn-outline-info me-1"
                      data-invoice="<?= $invoice_payload; ?>"
                      onclick="openInvoiceModal(this)"
                      title="View & Print Invoice">
                      <i class="bi bi-printer"></i> View
                    </button>
                    <div class="dropdown d-inline-block" data-bs-auto-close="outside">
                      <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-toggle="dropdown" aria-expanded="false" aria-label="More actions for invoice <?= htmlspecialchars($sale['invoice_no'], ENT_QUOTES, 'UTF-8'); ?>" title="More actions">
                        <i class="bi bi-three-dots-vertical"></i>
                      </button>
                      <ul class="dropdown-menu dropdown-menu-end">
                        <li>
                          <a class="dropdown-item" href="sale_returns.php?sale_id=<?= $sid; ?>">
                            <i class="bi bi-arrow-counterclockwise me-2"></i>Return
                          </a>
                        </li>
                        <?php if ($can_edit_invoices): ?>
                          <li>
                            <button type="button" class="dropdown-item" data-invoice="<?= $invoice_payload; ?>" onclick="openEditInvoiceModal(this)">
                              <i class="bi bi-pencil me-2"></i>Edit
                            </button>
                          </li>
                        <?php endif; ?>
                        <?php if ($can_delete_invoices): ?>
                          <li>
                            <form method="POST" action="sales_invoices.php" onsubmit="return confirm('Delete this invoice? Sold stock will be added back to products.');">
                              <input type="hidden" name="action" value="delete_sale">
                              <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($invoice_csrf_token, ENT_QUOTES, 'UTF-8'); ?>">
                              <input type="hidden" name="sale_id" value="<?= $sid; ?>">
                              <button type="submit" class="dropdown-item text-danger">
                                <i class="bi bi-trash me-2"></i>Delete
                              </button>
                            </form>
                          </li>
                        <?php endif; ?>
                      </ul>
                    </div>
                  </td>
                </tr>
              <?php endforeach; ?>
              <tr id="invoiceEmptyRow" class="d-none">
                <td colspan="10" class="text-center text-muted py-4 invoice-empty-message">No matching invoices found.</td>
              </tr>
            <?php else: ?>
              <tr>
                <td colspan="10" class="text-center text-muted py-4 invoice-empty-message">No sales invoices found.</td>
              </tr>
            <?php endif; ?>
          </tbody>
          <tfoot class="fw-bold border-top-2">
            <tr>
              <td class="invoice-total-label text-end" colspan="4">Total:</td>
              <td class="text-center text-primary"><?= number_format($total_qty_sum); ?></td>
              <td class="text-end"><?= number_format($total_sales_sum, 0); ?></td>
              <td class="text-end text-success"><?= number_format($total_paid_sum, 0); ?></td>
              <td class="text-end text-danger"><?= number_format($total_due_sum, 0); ?></td>
              <td class="text-end" data-column="profit"><?= number_format($total_profit_sum, 0); ?></td>
              <td></td>
            </tr>
          </tfoot>
        </table>
      </div>
    </div>
  </div>
</div>

<!-- Invoice View & Print Modal -->
<div class="modal fade" id="invoiceModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-lg modal-dialog-scrollable">
    <div class="modal-content">
      <div class="modal-header no-print">
        <h5 class="modal-title">Invoice Details</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body" id="printableInvoiceArea">
        <div class="d-flex justify-content-between align-items-start border-bottom pb-3 mb-3">
          <div>
            <h4 class="mb-1 fw-bold">AmarShop</h4>
            <div class="text-muted small">Sales Invoice / Cash Memo</div>
          </div>
          <div class="text-end">
            <div class="fw-bold text-primary" id="modalInvoiceNo"></div>
            <div class="small text-muted" id="modalInvoiceDate"></div>
          </div>
        </div>

        <div class="row mb-3">
          <div class="col-6">
            <div class="small text-muted">Customer:</div>
            <div class="fw-semibold" id="modalCustomerName"></div>
            <div class="small" id="modalCustomerPhone"></div>
          </div>
          <div class="col-6 text-end">
            <div class="small text-muted">Note:</div>
            <div class="small" id="modalInvoiceNote"></div>
          </div>
        </div>

        <table class="table table-bordered table-sm align-middle">
          <thead class="table-light">
            <tr>
              <th>#</th>
              <th>Code</th>
              <th>Product Name</th>
              <th class="text-end">Price</th>
              <th class="text-center">Qty</th>
              <th class="text-end">Total</th>
            </tr>
          </thead>
          <tbody id="modalInvoiceItems"></tbody>
        </table>

        <div class="row justify-content-end">
          <div class="col-6 col-md-5">
            <table class="table table-sm table-borderless mb-0">
              <tr>
                <td class="text-end">Sub Total:</td>
                <td class="text-end fw-semibold" id="modalSubTotal"></td>
              </tr>
              <tr>
                <td class="text-end">Discount:</td>
                <td class="text-end" id="modalDiscount"></td>
              </tr>
              <tr>
                <td class="text-end text-danger">Return:</td>
                <td class="text-end text-danger" id="modalReturnAmount"></td>
              </tr>
              <tr class="border-top">
                <td class="text-end fw-bold">Grand Total:</td>
                <td class="text-end fw-bold" id="modalGrandTotal"></td>
              </tr>
              <tr>
                <td class="text-end text-success fw-semibold">Paid Amount:</td>
                <td class="text-end text-success fw-semibold" id="modalPaidAmount"></td>
              </tr>
              <tr>
                <td class="text-end text-danger fw-bold">Baki (Due):</td>
                <td class="text-end text-danger fw-bold" id="modalDueAmount"></td>
              </tr>
            </table>
          </div>
        </div>
      </div>
      <div class="modal-footer no-print">
        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
        <button type="button" class="btn btn-primary" onclick="window.print()">
          <i class="bi bi-printer"></i> Print Invoice
        </button>
      </div>
    </div>
  </div>
</div>

<div class="modal fade" id="invoiceItemsModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-dialog-scrollable">
    <div class="modal-content">
      <div class="modal-header">
        <h2 class="modal-title h5">Invoice Items</h2>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body">
        <ul class="list-group list-group-flush" id="invoiceItemsList"></ul>
      </div>
    </div>
  </div>
</div>

<?php if ($can_edit_invoices): ?>
  <div class="modal fade" id="editInvoiceModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-scrollable modal-fullscreen-sm-down">
      <div class="modal-content">
        <form method="POST" action="sales_invoices.php" id="editInvoiceForm" onsubmit="return validateInvoiceEdit()">
          <input type="hidden" name="action" value="edit_sale">
          <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($invoice_csrf_token, ENT_QUOTES, 'UTF-8'); ?>">
          <input type="hidden" name="sale_id" id="editSaleId" value="">
          <div class="modal-header bg-primary text-white">
            <h5 class="modal-title">Edit Cash Memo <span id="editInvoiceNumber"></span></h5>
            <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
          </div>
          <div class="modal-body">
            <div class="row g-3 mb-3">
              <div class="col-md-4">
                <label class="form-label">Customer Name</label>
                <input type="text" name="customer_name" id="editCustomerName" class="form-control" maxlength="150" required>
              </div>
              <div class="col-md-4">
                <label class="form-label">Customer Phone</label>
                <input type="text" name="customer_phone" id="editCustomerPhone" class="form-control" maxlength="30">
              </div>
              <div class="col-md-4">
                <label class="form-label">Note</label>
                <input type="text" name="note" id="editInvoiceNote" class="form-control">
              </div>
            </div>
            <div class="alert alert-info py-2 d-none" id="editReturnsNotice" role="status">
              Recorded returns are shown as negative rows. Returned items cannot be removed, renamed, recoded, or reduced below their returned quantity.
            </div>
            <div class="d-flex justify-content-between align-items-center mb-2">
              <strong>Invoice items</strong>
              <button type="button" class="btn btn-sm btn-outline-primary" id="addInvoiceEditItemButton" onclick="addInvoiceEditItem(null, true)">
                <i class="bi bi-plus-circle"></i> Add custom item
              </button>
            </div>
            <div class="table-responsive">
              <table class="table table-bordered align-middle">
                <thead class="table-light">
                  <tr>
                    <th style="width: 14%;">Code</th>
                    <th>Item</th>
                    <th style="width: 12%;" class="text-center">Qty</th>
                    <th style="width: 16%;" class="text-end">Price</th>
                    <th style="width: 16%;" class="text-end">Total</th>
                    <th style="width: 5%;"></th>
                  </tr>
                </thead>
                <tbody id="editInvoiceItems"></tbody>
              </table>
            </div>
            <div class="mt-4 d-none" id="editReturnsSection">
              <h3 class="h6 text-danger">Sales returns</h3>
              <div class="table-responsive">
                <table class="table table-sm table-bordered align-middle">
                  <thead class="table-light">
                    <tr><th>Date / Return</th><th>Code</th><th>Product Name</th><th class="text-end">Price</th><th class="text-center">Qty</th><th class="text-end">Total</th></tr>
                  </thead>
                  <tbody id="editInvoiceReturns"></tbody>
                </table>
              </div>
            </div>
            <div class="row justify-content-end">
              <div class="col-md-5 col-lg-4">
                <div class="mb-2">
                  <label class="form-label">Discount</label>
                  <input type="number" step="1" min="0" name="discount_amount" id="editDiscountAmount" class="form-control text-end" oninput="recalculateInvoiceEdit()">
                </div>
                <dl class="row mb-0">
                  <dt class="col-7 text-end">Subtotal</dt>
                  <dd class="col-5 text-end" id="editSubtotal">0</dd>
                  <dt class="col-7 text-end text-danger">Return</dt>
                  <dd class="col-5 text-end text-danger" id="editReturnAmount">0</dd>
                  <dt class="col-7 text-end">Paid</dt>
                  <dd class="col-5 text-end text-success"><input type="number" step="1" min="0" name="paid_amount" id="editPaidAmount" class="form-control form-control-sm text-end" oninput="recalculateInvoiceEdit()" required></dd>
                  <dt class="col-7 text-end">New total</dt>
                  <dd class="col-5 text-end fw-bold" id="editGrandTotal">0</dd>
                  <dt class="col-7 text-end text-danger">New due</dt>
                  <dd class="col-5 text-end fw-bold text-danger" id="editDueAmount">0</dd>
                </dl>
                <div class="form-text text-end">Paid amount cannot exceed the invoice total or be less than previously recorded due collections.</div>
              </div>
            </div>
          </div>
          <div class="modal-footer">
            <div class="me-auto">
              <label class="form-label mb-1" for="editInvoiceDate">Invoice Date</label>
              <input type="date" name="invoice_date" id="editInvoiceDate" class="form-control" required>
            </div>
            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
            <button type="submit" class="btn btn-primary"><i class="bi bi-check2-circle"></i> Save Invoice</button>
          </div>
        </form>
      </div>
    </div>
  </div>
<?php endif; ?>

<script>
  const invoiceTable = document.getElementById('invoiceTable');
  const invoiceColumnToggles = document.querySelectorAll('.invoice-column-toggle');
  const optionalInvoiceColumns = ['date', 'time', 'profit'];

  function updateInvoiceTableSpans() {
    const visibleDateTimeColumns = optionalInvoiceColumns
      .filter(column => column === 'date' || column === 'time')
      .filter(column => invoiceTable.classList.contains(`show-${column}-column`))
      .length;
    const totalLabel = invoiceTable.querySelector('.invoice-total-label');
    if (totalLabel) {
      totalLabel.colSpan = 2 + visibleDateTimeColumns;
    }

    const visibleColumnCount = 7 + optionalInvoiceColumns
      .filter(column => invoiceTable.classList.contains(`show-${column}-column`))
      .length;
    invoiceTable.querySelectorAll('.invoice-empty-message').forEach(cell => {
      cell.colSpan = visibleColumnCount;
    });
  }

  optionalInvoiceColumns.forEach(column => {
    const visible = localStorage.getItem(`amarshop_invoice_${column}_visible`) === 'true';
    invoiceTable.classList.toggle(`show-${column}-column`, visible);
    invoiceColumnToggles.forEach(toggle => {
      if (toggle.dataset.invoiceColumnToggle === column) {
        toggle.checked = visible;
      }
    });
  });
  updateInvoiceTableSpans();

  invoiceColumnToggles.forEach(toggle => {
    toggle.addEventListener('change', () => {
      const column = toggle.dataset.invoiceColumnToggle;
      const visible = toggle.checked;
      invoiceTable.classList.toggle(`show-${column}-column`, visible);
      invoiceColumnToggles.forEach(otherToggle => {
        if (otherToggle.dataset.invoiceColumnToggle === column) {
          otherToggle.checked = visible;
        }
      });
      localStorage.setItem(`amarshop_invoice_${column}_visible`, String(visible));
      updateInvoiceTableSpans();
    });
  });

  function openInvoiceItemsModal(button) {
    const items = JSON.parse(button.dataset.items || '[]');
    const returns = JSON.parse(button.dataset.returns || '[]');
    const list = document.getElementById('invoiceItemsList');
    list.replaceChildren();
    items.forEach(item => {
      const row = document.createElement('li');
      row.className = 'list-group-item d-flex justify-content-between gap-3';
      const name = document.createElement('span');
      name.textContent = item.name;
      const quantity = document.createElement('span');
      quantity.className = 'badge bg-secondary rounded-pill';
      quantity.textContent = item.quantity;
      row.append(name, quantity);
      list.appendChild(row);
    });
    returns.forEach(saleReturn => {
      const heading = document.createElement('li');
      heading.className = 'list-group-item fw-semibold text-danger bg-light';
      heading.textContent = `Return — ${saleReturn.date}`;
      list.appendChild(heading);
      saleReturn.items.forEach(item => {
        const row = document.createElement('li');
        row.className = 'list-group-item d-flex justify-content-between gap-3 text-danger';
        const name = document.createElement('span');
        name.textContent = `${item.product_name} · ${item.product_code} — -${item.line_total}`;
        const quantity = document.createElement('span');
        quantity.className = 'badge bg-danger rounded-pill';
        quantity.textContent = `-${item.quantity}`;
        row.append(name, quantity);
        list.appendChild(row);
      });
    });
    bootstrap.Modal.getOrCreateInstance(document.getElementById('invoiceItemsModal')).show();
  }

  function filterInvoiceRows() {
    const query = document.getElementById('invoiceSearchInput').value.trim().toLowerCase();
    const rows = document.querySelectorAll('.invoice-row');
    const emptyRow = document.getElementById('invoiceEmptyRow');
    const invoiceCount = document.getElementById('invoiceCount');
    let visible = 0;

    rows.forEach(row => {
      const text = row.dataset.search || '';
      const match = text.includes(query);
      row.style.display = match ? '' : 'none';
      if (match) visible++;
    });

    if (emptyRow) {
      emptyRow.classList.toggle('d-none', visible > 0 || rows.length === 0);
    }
    if (invoiceCount) {
      invoiceCount.textContent = String(visible);
    }
  }

  function openInvoiceModal(btn) {
    const data = JSON.parse(btn.dataset.invoice);
    document.getElementById('modalInvoiceNo').textContent = `Invoice No-${data.invoice_no}`;
    document.getElementById('modalInvoiceDate').textContent = data.date;
    document.getElementById('modalCustomerName').textContent = data.customer_name || 'Walk-in Customer';
    document.getElementById('modalCustomerPhone').textContent = data.customer_phone || '';
    document.getElementById('modalInvoiceNote').textContent = data.note || 'N/A';
    document.getElementById('modalSubTotal').textContent = data.sub_total;
    document.getElementById('modalDiscount').textContent = data.discount_amount;
    document.getElementById('modalReturnAmount').textContent = data.return_amount > 0 ? `-${data.return_amount}` : '0';
    document.getElementById('modalGrandTotal').textContent = data.grand_total;
    document.getElementById('modalPaidAmount').textContent = data.paid_amount;
    document.getElementById('modalDueAmount').textContent = data.due_amount;

    const tbody = document.getElementById('modalInvoiceItems');
    tbody.innerHTML = '';

    (data.items || []).forEach((item, idx) => {
      const tr = document.createElement('tr');
      tr.innerHTML = `
      <td>${idx + 1}</td>
      <td>${escapeHtml(item.product_code)}</td>
      <td>${escapeHtml(item.product_name)}</td>
      <td class="text-end">${Math.round(parseFloat(item.sell_price))}</td>
      <td class="text-center">${item.quantity}</td>
      <td class="text-end fw-semibold">${Math.round(parseFloat(item.total_price))}</td>
    `;
      tbody.appendChild(tr);
    });
    (data.returns || []).forEach(saleReturn => {
      const heading = document.createElement('tr');
      heading.className = 'table-danger fw-semibold';
      const headingCell = document.createElement('td');
      headingCell.colSpan = 6;
      headingCell.textContent = `Return — ${saleReturn.date} · ${saleReturn.return_code}`;
      heading.appendChild(headingCell);
      tbody.appendChild(heading);
      saleReturn.items.forEach(item => {
        const tr = document.createElement('tr');
        tr.className = 'text-danger';
        tr.innerHTML = `
          <td>-</td>
          <td>${escapeHtml(item.product_code)}</td>
          <td>${escapeHtml(item.product_name)}</td>
          <td class="text-end">${item.unit_price}</td>
          <td class="text-center">-${item.quantity}</td>
          <td class="text-end fw-semibold">-${item.line_total}</td>
        `;
        tbody.appendChild(tr);
      });
    });

    const modalEl = document.getElementById('invoiceModal');
    const modal = new bootstrap.Modal(modalEl);
    modal.show();
  }

  <?php if ($can_edit_invoices): ?>

    function openEditInvoiceModal(btn) {
      const data = JSON.parse(btn.dataset.invoice);
      editInvoiceHasReturns = (data.returns || []).length > 0;
      editInvoiceReturnAmount = Number(data.return_amount) || 0;
      document.getElementById('editSaleId').value = data.id;
      document.getElementById('editInvoiceNumber').textContent = data.invoice_no;
      document.getElementById('editInvoiceDate').value = data.invoice_date;
      document.getElementById('editCustomerName').value = data.customer_name || '';
      document.getElementById('editCustomerPhone').value = data.customer_phone || '';
      document.getElementById('editInvoiceNote').value = data.note || '';
      document.getElementById('editDiscountAmount').value = parseInt(String(data.discount_amount).replace(/,/g, ''), 10) || 0;
      document.getElementById('editPaidAmount').value = parseInt(String(data.paid_amount).replace(/,/g, ''), 10) || 0;

      const tbody = document.getElementById('editInvoiceItems');
      tbody.innerHTML = '';
      const returnedQuantities = {};
      (data.returns || []).forEach(saleReturn => {
        saleReturn.items.forEach(item => {
          returnedQuantities[item.sale_item_id] = (returnedQuantities[item.sale_item_id] || 0) + Number(item.quantity);
        });
      });
      (data.items || []).forEach(item => addInvoiceEditItem(item, false, returnedQuantities[item.id] || 0));
      renderEditInvoiceReturns(data.returns || []);
      document.getElementById('editReturnsNotice').classList.toggle('d-none', !editInvoiceHasReturns);
      document.getElementById('editReturnsSection').classList.toggle('d-none', !editInvoiceHasReturns);
      recalculateInvoiceEdit();
      bootstrap.Modal.getOrCreateInstance(document.getElementById('editInvoiceModal')).show();
    }

    let editInvoiceHasReturns = false;
    let editInvoiceReturnAmount = 0;

    function renderEditInvoiceReturns(returns) {
      const tbody = document.getElementById('editInvoiceReturns');
      tbody.replaceChildren();
      returns.forEach(saleReturn => {
        saleReturn.items.forEach(item => {
          const row = document.createElement('tr');
          row.className = 'text-danger';
          [
            `${saleReturn.date} · ${saleReturn.return_code}`,
            item.product_code,
            item.product_name,
            String(item.unit_price),
            `-${item.quantity}`,
            `-${item.line_total}`,
          ].forEach((value, index) => {
            const cell = document.createElement('td');
            cell.textContent = value;
            if (index === 3 || index === 5) cell.classList.add('text-end');
            if (index === 4) cell.classList.add('text-center');
            row.appendChild(cell);
          });
          tbody.appendChild(row);
        });
      });
    }

    function addInvoiceEditItem(item = null, focusCode = false, returnedQuantity = 0) {
      const tr = document.createElement('tr');
      const tracked = item && parseInt(item.product_id, 10) > 0;
      tr.innerHTML = `
    <td>
      <input type="hidden" name="item_id[]" value="${item ? Number(item.id) : 0}">
      <input type="text" name="item_code[]" class="form-control form-control-sm edit-item-code" maxlength="100" ${tracked || returnedQuantity > 0 ? 'readonly' : ''}>
    </td>
    <td><input type="text" name="item_name[]" class="form-control form-control-sm edit-item-name" maxlength="255" required ${tracked || returnedQuantity > 0 ? 'readonly' : ''}></td>
    <td><input type="number" name="item_quantity[]" class="form-control form-control-sm text-center edit-item-quantity" min="${Math.max(1, returnedQuantity)}" step="1" value="1" required></td>
    <td><input type="number" name="item_sell_price[]" class="form-control form-control-sm text-end edit-item-price" min="0" step="1" value="0" required></td>
    <td class="text-end fw-semibold edit-item-total">0</td>
    <td class="text-center"><button type="button" class="btn btn-sm btn-outline-danger" onclick="this.closest('tr').remove(); recalculateInvoiceEdit();" aria-label="Remove item" ${returnedQuantity > 0 ? 'disabled' : ''}><i class="bi bi-x-lg"></i></button></td>
  `;
      if (item) {
        tr.querySelector('.edit-item-code').value = item.product_code || '';
        tr.querySelector('.edit-item-name').value = item.product_name || '';
        tr.querySelector('.edit-item-quantity').value = item.quantity;
        tr.querySelector('.edit-item-price').value = item.sell_price;
      } else {
        tr.querySelector('.edit-item-code').value = 'CUSTOM';
      }
      tr.querySelectorAll('.edit-item-quantity, .edit-item-price').forEach(input => {
        input.addEventListener('input', recalculateInvoiceEdit);
      });
      document.getElementById('editInvoiceItems').appendChild(tr);
      recalculateInvoiceEdit();
      if (focusCode) {
        tr.querySelector('.edit-item-code').focus();
      }
    }

    function recalculateInvoiceEdit() {
      let subtotal = 0;
      document.querySelectorAll('#editInvoiceItems tr').forEach(row => {
        const quantity = parseInt(row.querySelector('.edit-item-quantity').value, 10) || 0;
        const price = parseInt(row.querySelector('.edit-item-price').value, 10) || 0;
        const lineTotal = quantity * price;
        row.querySelector('.edit-item-total').textContent = lineTotal;
        subtotal += lineTotal;
      });
      const discount = parseInt(document.getElementById('editDiscountAmount').value, 10) || 0;
      const returnAmount = editInvoiceReturnAmount;
      const grandTotal = Math.max(0, subtotal - discount - returnAmount);
      const paid = parseInt(document.getElementById('editPaidAmount').value, 10) || 0;
      document.getElementById('editSubtotal').textContent = subtotal;
      document.getElementById('editReturnAmount').textContent = returnAmount > 0 ? `-${returnAmount}` : '0';
      document.getElementById('editGrandTotal').textContent = grandTotal;
      document.getElementById('editDueAmount').textContent = Math.max(0, grandTotal - paid);
    }

    function validateInvoiceEdit() {
      const rows = document.querySelectorAll('#editInvoiceItems tr');
      if (!rows.length) {
        alert('An invoice must contain at least one item.');
        return false;
      }
      const subtotal = parseInt(document.getElementById('editSubtotal').textContent, 10) || 0;
      const discount = parseInt(document.getElementById('editDiscountAmount').value, 10) || 0;
      const grandTotal = subtotal - discount;
      const paid = parseInt(document.getElementById('editPaidAmount').value, 10) || 0;
      if (discount > subtotal || paid > grandTotal) {
        alert('Discount cannot exceed subtotal, and the paid amount cannot exceed the invoice total.');
        return false;
      }
      if (grandTotal > paid) {
        const customer = document.getElementById('editCustomerName').value.trim();
        if (!customer || customer.toLowerCase() === 'walk-in customer') {
          alert('A customer name is required when the invoice has a due balance.');
          document.getElementById('editCustomerName').focus();
          return false;
        }
      }
      return true;
    }

    document.getElementById('editInvoiceForm')?.addEventListener('keydown', function(event) {
      if (event.key !== 'Enter') return;

      const input = event.target;
      const row = input.closest('#editInvoiceItems tr');
      if (!row) return;

      let nextInput = null;
      if (input.classList.contains('edit-item-code')) {
        nextInput = row.querySelector('.edit-item-name');
      } else if (input.classList.contains('edit-item-name')) {
        nextInput = row.querySelector('.edit-item-quantity');
      } else if (input.classList.contains('edit-item-quantity')) {
        nextInput = row.querySelector('.edit-item-price');
      } else if (input.classList.contains('edit-item-price')) {
        nextInput = row.nextElementSibling?.querySelector('.edit-item-code');
      } else {
        return;
      }

      event.preventDefault();
      if (nextInput) {
        nextInput.focus();
        if (typeof nextInput.select === 'function' && nextInput.tagName === 'INPUT') {
          nextInput.select();
        }
      } else if (input.classList.contains('edit-item-price')) {
        this.requestSubmit();
      }
    });
  <?php endif; ?>

  function escapeHtml(str) {
    return String(str ?? '')
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;');
  }

  const requestedInvoiceNo = new URLSearchParams(window.location.search).get('invoice_no');
  if (requestedInvoiceNo) {
    const invoiceRow = Array.from(document.querySelectorAll('.invoice-row'))
      .find(row => row.dataset.invoiceNo === requestedInvoiceNo);
    const viewButton = invoiceRow?.querySelector('[data-invoice]');
    if (invoiceRow && viewButton) {
      invoiceRow.scrollIntoView({ block: 'center' });
      openInvoiceModal(viewButton);
    }
  }
</script>

<?php include_once 'includes/footer.php'; ?>