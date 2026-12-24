<?php
require_once 'auth/config.php';
require_admin();

// AJAX Live Product Search Endpoint (Fast autocomplete for 2000+ products)
if (isset($_GET['ajax_search_product'])) {
    header('Content-Type: application/json; charset=utf-8');
    $term = trim($_GET['ajax_search_product']);

    if ($term === '') {
        echo json_encode([]);
        exit;
    }

    $like_term = '%' . $term . '%';
    $prefix_term = $term . '%';

    $search_stmt = $pdo->prepare("
        SELECT id, product_code, name, category_name, sell_price, discount_percent, stock
        FROM products
        WHERE deleted_at IS NULL
          AND stock > 0
          AND (product_code LIKE :like1 OR name LIKE :like2 OR category_name LIKE :like3)
        ORDER BY 
            CASE 
                WHEN product_code = :exact THEN 1
                WHEN product_code LIKE :prefix1 THEN 2
                WHEN name LIKE :prefix2 THEN 3
                ELSE 4
            END,
            name ASC
        LIMIT 20
    ");

    $search_stmt->execute([
        'like1'   => $like_term,
        'like2'   => $like_term,
        'like3'   => $like_term,
        'exact'   => $term,
        'prefix1' => $prefix_term,
        'prefix2' => $prefix_term,
    ]);

    $results = [];
    foreach ($search_stmt->fetchAll(PDO::FETCH_ASSOC) as $p) {
        $base_sell = (float)$p['sell_price'];
        $disc_pct  = (float)($p['discount_percent'] ?? 0);
        $net_sell  = $disc_pct > 0 ? round($base_sell - ($base_sell * $disc_pct / 100)) : round($base_sell);

        $results[] = [
            'id'            => (int)$p['id'],
            'product_code'  => $p['product_code'],
            'name'          => $p['name'],
            'category_name' => $p['category_name'],
            'stock'         => (int)$p['stock'],
            'net_price'     => (int)$net_sell,
        ];
    }

    echo json_encode($results);
    exit;
}

$page_title = "Cash Memo";
$current_page = "sales";

// Handle New Sale Submission
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'create_sale') {
    try {
        $raw_customer_name = trim($_POST['customer_name'] ?? '');
        $customer_phone    = trim($_POST['customer_phone'] ?? '');
        $discount_amt      = max(0, (int)round((float)($_POST['discount_amount'] ?? 0)));
        $note              = trim($_POST['note'] ?? '');
        $sale_date         = trim((string)($_POST['sale_date'] ?? date('Y-m-d')));
        $sale_date_parts   = explode('-', $sale_date);
        if (count($sale_date_parts) !== 3 ||
            !checkdate((int)$sale_date_parts[1], (int)$sale_date_parts[2], (int)$sale_date_parts[0])) {
            throw new RuntimeException('Please select a valid sale date.');
        }

        $product_ids = $_POST['product_id'] ?? [];
        $quantities  = $_POST['quantity'] ?? [];
        $sell_prices = $_POST['sell_price'] ?? [];
        $product_names = $_POST['product_name'] ?? [];
        $allow_custom_items = ($_POST['allow_custom_items'] ?? '') === '1';

        if (empty($product_ids) || !is_array($product_ids) || !is_array($quantities) ||
            !is_array($sell_prices) || !is_array($product_names)) {
            throw new RuntimeException("Please add at least one product to sell.");
        }

        $items_to_sell = [];
        $custom_items = [];
        $in_stock_custom_match_stmt = $pdo->prepare("
            SELECT product_code, name
            FROM products
            WHERE deleted_at IS NULL AND stock > 0
              AND (product_code = :product_code OR name = :product_name)
            LIMIT 1
        ");
        foreach ($product_ids as $idx => $pid_raw) {
            $pid   = (int)$pid_raw;
            $qty   = (int)($quantities[$idx] ?? 0);
            $price = (int)round((float)($sell_prices[$idx] ?? 0));
            $item_name = trim((string)($product_names[$idx] ?? ''));

            if ($pid <= 0) {
                if ($item_name === '') {
                    continue;
                }
                if (!$allow_custom_items) {
                    throw new RuntimeException("Select a product from the suggestions or enable custom item sales.");
                }
                if ($qty <= 0 || $price < 0) {
                    throw new RuntimeException("Custom item quantity must be positive and price cannot be negative.");
                }
                $in_stock_custom_match_stmt->execute([
                    'product_code' => $item_name,
                    'product_name' => $item_name,
                ]);
                $in_stock_match = $in_stock_custom_match_stmt->fetch(PDO::FETCH_ASSOC);
                if ($in_stock_match) {
                    throw new RuntimeException("'{$in_stock_match['name']}' has stock. Select it from the suggestions so inventory is deducted.");
                }
                $custom_items[] = [
                    'product_name' => $item_name,
                    'quantity' => $qty,
                    'sell_price' => $price,
                ];
                continue;
            }
            if ($qty <= 0) {
                continue;
            }
            if ($price < 0) {
                throw new RuntimeException("Sell price cannot be negative.");
            }

            if (!isset($items_to_sell[$pid])) {
                $items_to_sell[$pid] = [
                    'product_id' => $pid,
                    'quantity'   => 0,
                    'sell_price' => $price,
                ];
            }
            $items_to_sell[$pid]['quantity'] += $qty;
            $items_to_sell[$pid]['sell_price'] = $price;
        }

        if (empty($items_to_sell) && empty($custom_items)) {
            throw new RuntimeException("Please search and select at least one valid product.");
        }

        $pdo->beginTransaction();

        $sub_total = 0;
        $prepared_items = [];

        $lock_stmt = $pdo->prepare("
            SELECT id, product_code, name, purchase_price, sell_price, stock 
            FROM products 
            WHERE id = :id AND deleted_at IS NULL 
            FOR UPDATE
        ");

        foreach ($items_to_sell as $pid => $item) {
            $lock_stmt->execute(['id' => $pid]);
            $prod = $lock_stmt->fetch(PDO::FETCH_ASSOC);

            if (!$prod) {
                throw new RuntimeException("Selected product (ID: {$pid}) not found.");
            }

            $available_stock = (int)$prod['stock'];
            if ($item['quantity'] > $available_stock) {
                throw new RuntimeException("Insufficient stock for '{$prod['name']}' ({$prod['product_code']}). Available: {$available_stock}, Requested: {$item['quantity']}.");
            }

            $line_total = (int)round($item['sell_price'] * $item['quantity']);
            $sub_total += $line_total;

            $prepared_items[] = [
                'product_id'     => $prod['id'],
                'product_code'   => $prod['product_code'],
                'product_name'   => $prod['name'],
                'purchase_price' => (int)round((float)$prod['purchase_price']),
                'sell_price'     => $item['sell_price'],
                'quantity'       => $item['quantity'],
                'total_price'    => $line_total,
            ];
        }

        foreach ($custom_items as $item) {
            $line_total = (int)round($item['sell_price'] * $item['quantity']);
            $sub_total += $line_total;
            $prepared_items[] = [
                'product_id'     => 0,
                'product_code'   => 'CUSTOM',
                'product_name'   => $item['product_name'],
                'purchase_price' => 0,
                'sell_price'     => $item['sell_price'],
                'quantity'       => $item['quantity'],
                'total_price'    => $line_total,
            ];
        }

        if ($discount_amt > $sub_total) {
            throw new RuntimeException("Discount cannot exceed Sub Total (" . number_format($sub_total, 0) . ").");
        }

        $grand_total = (int)($sub_total - $discount_amt);
        $paid_amount = isset($_POST['paid_amount']) && $_POST['paid_amount'] !== ''
            ? max(0, (int)round((float)$_POST['paid_amount']))
            : $grand_total;

        if ($paid_amount > $grand_total) {
            throw new RuntimeException("Paid amount (" . number_format($paid_amount, 0) . ") cannot exceed Grand Total (" . number_format($grand_total, 0) . ").");
        }

        $due_amount = (int)($grand_total - $paid_amount);

        // If there is any due amount, customer name is strictly required
        if ($due_amount > 0 && ($raw_customer_name === '' || strcasecmp($raw_customer_name, 'Walk-in Customer') === 0)) {
            throw new RuntimeException("বাকি (Due: " . number_format($due_amount, 0) . ") থাকলে অবশ্যই কাস্টমারের নাম লিখতে হবে!");
        }

        $customer_name = $raw_customer_name !== '' ? $raw_customer_name : 'Walk-in Customer';
        $invoice_no    = 'TMP-' . strtoupper(bin2hex(random_bytes(8)));
        $created_by    = $_SESSION['user_id'] ?? ($_SESSION['admin_id'] ?? null);
        $now           = date('Y-m-d H:i:s');
        $sale_created_at = $sale_date . ' ' . date('H:i:s');

        $sale_stmt = $pdo->prepare("
            INSERT INTO sales (invoice_no, customer_name, customer_phone, sub_total, discount_amount, grand_total, paid_amount, due_amount, note, created_by, created_at)
            VALUES (:invoice_no, :customer_name, :customer_phone, :sub_total, :discount_amount, :grand_total, :paid_amount, :due_amount, :note, :created_by, :created_at)
        ");
        $sale_stmt->execute([
            'invoice_no'      => $invoice_no,
            'customer_name'   => $customer_name,
            'customer_phone'  => $customer_phone,
            'sub_total'       => $sub_total,
            'discount_amount' => $discount_amt,
            'grand_total'     => $grand_total,
            'paid_amount'     => $paid_amount,
            'due_amount'      => $due_amount,
            'note'            => $note,
            'created_by'      => $created_by,
            'created_at'      => $sale_created_at,
        ]);

        $sale_id = (int)$pdo->lastInsertId();
        $invoice_no = str_pad((string)$sale_id, 3, '0', STR_PAD_LEFT);
        $pdo->prepare('UPDATE sales SET invoice_no = :invoice_no WHERE id = :id')
            ->execute(['invoice_no' => $invoice_no, 'id' => $sale_id]);

        $item_insert_stmt = $pdo->prepare("
            INSERT INTO sale_items (sale_id, product_id, product_code, product_name, purchase_price, sell_price, quantity, total_price)
            VALUES (:sale_id, :product_id, :product_code, :product_name, :purchase_price, :sell_price, :quantity, :total_price)
        ");

        $stock_deduct_stmt = $pdo->prepare("
            UPDATE products 
            SET stock = stock - :qty, updated_at = :updated_at 
            WHERE id = :id
        ");

        foreach ($prepared_items as $p_item) {
            $item_insert_stmt->execute([
                'sale_id'        => $sale_id,
                'product_id'     => $p_item['product_id'],
                'product_code'   => $p_item['product_code'],
                'product_name'   => $p_item['product_name'],
                'purchase_price' => $p_item['purchase_price'],
                'sell_price'     => $p_item['sell_price'],
                'quantity'       => $p_item['quantity'],
                'total_price'    => $p_item['total_price'],
            ]);

            if ((int)$p_item['product_id'] > 0) {
                $stock_deduct_stmt->execute([
                    'qty'        => $p_item['quantity'],
                    'updated_at' => $now,
                    'id'         => $p_item['product_id'],
                ]);
            }
        }

        $pdo->commit();
        $due_msg = $due_amount > 0 ? " | Due ({$customer_name}): " . number_format($due_amount, 0) : " | Full Paid";
        $_SESSION['success'] = "Sale recorded! Invoice: {$invoice_no}{$due_msg}";
        header("Location: cash_memo.php");
        exit;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $_SESSION['error'] = $e->getMessage();
        header("Location: cash_memo.php");
        exit;
    }
}

// Fetch quick stats (Today's Sales, Total Sales, Net Profit, Total Due)
$today_date = date('Y-m-d');
$stats_stmt = $pdo->prepare("
    SELECT 
        COALESCE(SUM(grand_total), 0) AS all_sales,
        COALESCE(SUM(CASE WHEN DATE(created_at) = :today THEN grand_total ELSE 0 END), 0) AS today_sales,
        COALESCE(SUM(due_amount), 0) AS total_due
    FROM sales
");
$stats_stmt->execute(['today' => $today_date]);
$sales_stats = $stats_stmt->fetch(PDO::FETCH_ASSOC);

$profit_stmt = $pdo->query("
    SELECT 
        COALESCE(SUM(CASE WHEN si.product_id > 0 THEN (si.sell_price - si.purchase_price) * si.quantity ELSE 0 END), 0) -
        COALESCE((SELECT SUM(discount_amount) FROM sales), 0) AS net_profit
    FROM sale_items si
");
$net_profit = (int)round((float)$profit_stmt->fetchColumn());

include_once 'includes/header.php';
?>

<style>
.sales-page-scroll-container {
  height: calc(100vh - 75px);
  overflow-y: auto;
  overflow-x: hidden;
  padding-bottom: 80px;
}
.product-autocomplete-wrapper {
  position: relative;
}
.product-suggestions-list {
  position: absolute;
  top: 100%;
  left: 0;
  right: 0;
  z-index: 1055;
  max-height: 240px;
  overflow-y: auto;
  background: var(--bs-body-bg, #fff);
  color: var(--bs-body-color, #212529);
  border: 1px solid var(--bs-border-color, #ced4da);
  border-top: none;
  border-radius: 0 0 6px 6px;
  box-shadow: 0 6px 16px rgba(0,0,0,0.25);
}
.product-suggestion-item {
  padding: 8px 12px;
  cursor: pointer;
  border-bottom: 1px solid var(--bs-border-color-translucent, rgba(0,0,0,0.1));
  display: flex;
  justify-content: space-between;
  align-items: center;
  gap: 8px;
}
.product-suggestion-item:last-child {
  border-bottom: none;
}
.product-suggestion-item:hover,
.product-suggestion-item.active {
  background-color: rgba(25, 135, 84, 0.18);
}

/* Mobile-only compact refinements */
@media (max-width: 767.98px) {
  .summary-card-value {
    font-size: 1.05rem !important;
  }
  .memo-header-bar {
    flex-wrap: nowrap !important;
    gap: 0.35rem !important;
    padding: 0.5rem 0.6rem !important;
  }
  .memo-header-controls {
    flex-wrap: nowrap !important;
    gap: 0.4rem !important;
  }
  .memo-header-controls .form-check-input {
    width: 2rem;
    height: 1rem;
  }
  .memo-header-controls .btn {
    padding: 0.2rem 0.45rem;
    font-size: 0.75rem;
    white-space: nowrap;
  }
  .mobile-compact-label {
    font-size: 0.75rem;
    margin-bottom: 0.2rem;
    white-space: nowrap;
  }
  .mobile-compact-control {
    font-size: 0.78rem;
    padding: 0.3rem 0.4rem;
  }
  #saleItemsTable th,
  #saleItemsTable td {
    padding: 0.4rem 0.35rem;
    font-size: 0.8rem;
  }
  .confirm-sale-btn {
    font-size: 0.95rem !important;
    padding: 0.55rem 0.85rem !important;
  }
}



@media (max-width: 767.98px) {
  .summary-row-one-line {
    --bs-gutter-x: 0.25rem;
    --bs-gutter-y: 0.25rem;
  }
  .summary-row-one-line .card-body {
    padding: 0.35rem 0.2rem !important;
  }
  .summary-row-one-line .summary-label {
    font-size: 0.56rem !important;
    line-height: 1.1;
  }
  .summary-row-one-line .summary-val {
    font-size: 0.78rem !important;
    line-height: 1.15;
  }
  .summary-row-one-line .summary-cash-btn {
    padding: 0.1rem 0.25rem !important;
    font-size: 0.58rem !important;
    margin-top: 0.15rem !important;
  }
}
</style>

<div class="sales-page-scroll-container px-2">
<div class="my-3">
  <div class="row g-2 row-cols-5 summary-row-one-line">
    <div class="col">
      <div class="card border-0 shadow-sm h-100">
        <div class="card-body py-2 py-lg-3 px-2 px-lg-3">
          <div class="text-muted small text-truncate summary-label">Today's Sales</div>
          <div class="fs-5 fs-lg-4 fw-bold text-primary text-truncate summary-val"><?= number_format((int)round((float)$sales_stats['today_sales']), 0); ?></div>
        </div>
      </div>
    </div>

    <div class="col">
      <div class="card border-0 shadow-sm h-100">
        <div class="card-body py-2 py-lg-3 px-2 px-lg-3">
          <div class="text-muted small text-truncate summary-label">Total Sales</div>
          <div class="fs-5 fs-lg-4 fw-bold text-success text-truncate summary-val"><?= number_format((int)round((float)$sales_stats['all_sales']), 0); ?></div>
        </div>
      </div>
    </div>

    <div class="col">
      <div class="card border-0 shadow-sm h-100">
        <div class="card-body py-2 py-lg-3 px-2 px-lg-3">
          <div class="text-muted small text-truncate summary-label">
            <span class="d-none d-md-inline">Estimated Net Profit</span>
            <span class="d-inline d-md-none">Net Profit</span>
          </div>
          <div class="fs-5 fs-lg-4 fw-bold text-truncate summary-val"><?= number_format($net_profit, 0); ?></div>
        </div>
      </div>
    </div>

    <div class="col">
      <div class="card border-0 shadow-sm h-100">
        <div class="card-body py-2 py-lg-3 px-2 px-lg-3">
          <div class="text-muted small text-truncate summary-label">
            <span class="d-none d-md-inline">Total Baki (Due)</span>
            <span class="d-inline d-md-none">Total Baki</span>
          </div>
          <div class="fs-5 fs-lg-4 fw-bold text-truncate summary-val"><strong class="text-danger"><?= number_format((int)round((float)$sales_stats['total_due']), 0); ?></strong></div>
        </div>
      </div>
    </div>

    <div class="col">
      <div class="card border-0 shadow-sm h-100">
        <div class="card-body py-2 py-lg-3 px-2 px-lg-3">
          <div class="text-muted small text-truncate summary-label "><span class="d-none d-md-inline">নগদান</span></div>
          <a href="cash_flow.php" class="btn btn-sm btn-outline-primary mt-1 summary-cash-btn">
            <i class="bi bi-cash-stack"></i>
            <span class="d-none d-md-inline">Cash Flow</span>
            <span class="d-inline d-md-none">Cash</span>
          </a>
        </div>
      </div>
    </div>
  </div>
</div>

  <!-- Alerts -->
  <?php if (isset($_SESSION['success'])): ?>
    <div class="alert alert-success alert-dismissible fade show" role="alert">
      <?= htmlspecialchars($_SESSION['success']); unset($_SESSION['success']); ?>
      <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
    </div>
  <?php endif; ?>

  <?php if (isset($_SESSION['error'])): ?>
    <div class="alert alert-danger alert-dismissible fade show" role="alert">
      <?= htmlspecialchars($_SESSION['error']); unset($_SESSION['error']); ?>
      <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
    </div>
  <?php endif; ?>

  <!-- New Sale Form -->
  <div class="card border-0 shadow-sm mb-4">
    <div class="card-header bg-success text-white fw-semibold d-flex justify-content-between align-items-center gap-2 memo-header-bar">
      <span class="text-nowrap">
        <i class="bi bi-cart-plus"></i>
        <span class="d-none d-md-inline">New Sale Entry</span>
        <span class="d-inline d-md-none">New</span>
      </span>
      <div class="d-flex align-items-center justify-content-end gap-2 gap-md-3 ms-auto memo-header-controls">
        <div class="form-check form-switch mb-0 d-flex align-items-center gap-1 gap-md-2" title="Allows items missing from the catalog or currently out of stock">
          <label class="form-check-label fw-semibold small text-nowrap" for="allowCustomItems">
            <span class="d-none d-md-inline">Allow custom items</span>
            <span class="d-inline d-md-none">Custom</span>
          </label>
          <input class="form-check-input m-0 border-light" type="checkbox" role="switch" id="allowCustomItems" name="allow_custom_items" value="1" form="saleForm">
        </div>
        <button type="button" class="btn btn-sm btn-light" onclick="addSaleRow(true)">
          <i class="bi bi-plus-circle"></i>
          <span class="d-none d-md-inline">Add Item</span>
          <span class="d-inline d-md-none">Add</span>
        </button>
      </div>
    </div>

    <div class="card-body">
      <form method="POST" action="cash_memo.php" id="saleForm" onsubmit="return validateSaleForm()">
        <input type="hidden" name="action" value="create_sale">

        <!-- Desktop: Name, Phone, Date, Note in 1 row | Mobile: Name, Phone, Date in 1 row, Note below -->
        <div class="row g-2 g-md-3 mb-3">
          <div class="col-4 col-md-3">
            <label class="form-label mobile-compact-label" id="customerNameLabel">
              <span class="d-none d-md-inline">Customer Name</span>
              <span class="d-inline d-md-none">Name</span>
              <span class="text-danger d-none" id="customerRequiredStar">* <span class="d-none d-md-inline">(বাকির জন্য আবশ্যক)</span></span>
            </label>
            <input type="text" name="customer_name" id="customerNameInput" class="form-control mobile-compact-control" placeholder="Walk-in Customer">
          </div>

          <div class="col-4 col-md-3">
            <label class="form-label mobile-compact-label">
              <span class="d-none d-md-inline">Customer Phone</span>
              <span class="d-inline d-md-none">Phone</span>
            </label>
            <input type="text" name="customer_phone" id="customerPhoneInput" class="form-control mobile-compact-control" placeholder="e.g. 017XXXXXXXX">
          </div>

          <div class="col-4 col-md-3">
            <label class="form-label mobile-compact-label" for="saleDateInput">
              <span class="d-none d-md-inline">Sale Date</span>
              <span class="d-inline d-md-none">Date</span>
            </label>
            <input type="date" name="sale_date" id="saleDateInput" class="form-control mobile-compact-control" value="<?= date('Y-m-d'); ?>" required>
          </div>

          <!-- Desktop Note -->
          <div class="col-md-3 d-none d-md-block">
            <label class="form-label">Note (Optional)</label>
            <input type="text" name="note" id="noteInputDesktop" class="form-control" placeholder="Cash / bKash / Note" oninput="syncNoteInputs(this)">
          </div>
        </div>

        <div class="table-responsive mb-3" style="overflow: visible;">
          <table class="table table-bordered align-middle mb-0" id="saleItemsTable">
            <thead>
              <tr>
                <th style="width: 42%;">
                  <span class="d-none d-md-inline">Search Product (Code or Name)</span>
                  <span class="d-inline d-md-none">Code</span>
                </th>
                <th style="width: 13%;" class="text-center">
                  <span class="d-none d-md-inline">In Stock</span>
                  <span class="d-inline d-md-none">Stock</span>
                </th>
                <th style="width: 15%;" class="text-end">
                  <span class="d-none d-md-inline">Sell Price</span>
                  <span class="d-inline d-md-none">Price</span>
                </th>
                <th style="width: 12%;" class="text-center">Qty</th>
                <th style="width: 13%;" class="text-end">Total</th>
                <th style="width: 5%;" class="text-center"></th>
              </tr>
            </thead>
            <tbody id="saleItemsBody">
              <tr class="sale-item-row">
                <td>
                  <div class="product-autocomplete-wrapper">
                    <input type="hidden" name="product_id[]" class="product-id-input" value="">
                    <div class="input-group input-group-sm">
                      <span class="input-group-text"><i class="bi bi-search"></i></span>
                      <input
                        type="text"
                        class="form-control product-search-input"
                        name="product_name[]"
                        placeholder="Type code or name (e.g. lungi-005 or Upohar)..."
                        autocomplete="off"
                        oninput="handleProductSearch(this)"
                        onkeydown="handleSearchKeydown(event, this)"
                      >
                      <button type="button" class="btn btn-outline-secondary clear-product-btn d-none" onclick="clearSelectedProduct(this)" title="Clear selection">
                        <i class="bi bi-x"></i>
                      </button>
                    </div>
                    <div class="product-suggestions-list d-none"></div>
                  </div>
                </td>
                <td class="text-center">
                  <span class="badge bg-secondary stock-badge">0</span>
                </td>
                <td>
                  <input type="number" step="1" min="0" name="sell_price[]" class="form-control form-control-sm text-end price-input" value="0" oninput="recalculateTotals()" required>
                </td>
                <td>
                  <input type="number" step="1" min="1" name="quantity[]" class="form-control form-control-sm text-center qty-input" value="1" oninput="recalculateTotals()" required>
                </td>
                <td class="text-end fw-bold row-total">0</td>
                <td class="text-center">
                  <button type="button" class="btn btn-sm btn-outline-danger" onclick="removeSaleRow(this)" title="Remove">
                    <i class="bi bi-x-lg"></i>
                  </button>
                </td>
              </tr>
            </tbody>
          </table>
        </div>

        <div class="row justify-content-between align-items-end g-3">
          <div class="col-md-6">
            <!-- Mobile Note box placed in the left/bottom area as drawn -->
            <div class="d-flex d-md-none align-items-center gap-2 mb-3">
              <label for="noteInputMobile" class="form-label mb-0 fw-semibold text-success">Note:</label>
              <input type="text" id="noteInputMobile" class="form-control form-control-sm border-success" placeholder="Cash / bKash / Note" oninput="syncNoteInputs(this)">
            </div>
            <button type="button" class="btn btn-outline-primary d-none d-md-inline" onclick="addSaleRow(true)">
              <i class="bi bi-plus-circle"></i> Add Another Item
            </button>
          </div>

          <div class="col-md-6 col-lg-5">
            <table class="table table-sm table-borderless mb-2">
              <tr>
                <td class="text-end fw-semibold">Sub Total:</td>
                <td class="text-end fw-bold" id="subTotalDisplay">0</td>
              </tr>
              <tr>
                <td class="text-end fw-semibold align-middle">Extra Discount:</td>
                <td style="width: 160px;">
                  <input type="number" step="1" min="0" name="discount_amount" id="discountInput" class="form-control form-control-sm text-end" value="0" oninput="recalculateTotals()">
                </td>
              </tr>
              <tr class="border-top">
                <td class="text-end fs-5 fw-bold text-success">Grand Total:</td>
                <td class="text-end fs-5 fw-bold text-success" id="grandTotalDisplay">0</td>
              </tr>
              <tr>
                <td class="text-end fw-semibold align-middle text-primary">Paid Amount:</td>
                <td>
                  <input type="number" step="1" min="0" name="paid_amount" id="paidAmountInput" class="form-control form-control-sm text-end fw-bold border-primary" value="0" oninput="onPaidAmountChange()" required>
                </td>
              </tr>
              <tr id="dueAmountRow" class="d-none">
                <td class="text-end fw-bold text-danger">Baki (Due):</td>
                <td class="text-end fw-bold fs-5 text-danger" id="dueAmountDisplay">0</td>
              </tr>
            </table>
            <button type="submit" class="btn btn-success btn-lg w-100 fw-semibold confirm-sale-btn">
              <i class="bi bi-check2-circle"></i>
              <span class="d-none d-md-inline">Confirm Sale & Deduct Stock</span>
              <span class="d-inline d-md-none">Confirm</span>
            </button>
          </div>
        </div>
      </form>
    </div>
  </div>
</div>

<script>
let searchDebounceTimer = null;
let paidManuallyEdited = false;

function syncNoteInputs(sourceInput) {
  const desktopNote = document.getElementById('noteInputDesktop');
  const mobileNote = document.getElementById('noteInputMobile');
  if (desktopNote && sourceInput !== desktopNote) desktopNote.value = sourceInput.value;
  if (mobileNote && sourceInput !== mobileNote) mobileNote.value = sourceInput.value;
}

function addSaleRow(focusInput = false) {
  const tbody = document.getElementById('saleItemsBody');
  const tr = document.createElement('tr');
  tr.className = 'sale-item-row';
  tr.innerHTML = `
    <td>
      <div class="product-autocomplete-wrapper">
        <input type="hidden" name="product_id[]" class="product-id-input" value="">
        <div class="input-group input-group-sm">
          <span class="input-group-text"><i class="bi bi-search"></i></span>
          <input
            type="text"
            class="form-control product-search-input"
            name="product_name[]"
            placeholder="Type code or name (e.g. lungi-005 or Upohar)..."
            autocomplete="off"
            oninput="handleProductSearch(this)"
            onkeydown="handleSearchKeydown(event, this)"
          >
          <button type="button" class="btn btn-outline-secondary clear-product-btn d-none" onclick="clearSelectedProduct(this)" title="Clear selection">
            <i class="bi bi-x"></i>
          </button>
        </div>
        <div class="product-suggestions-list d-none"></div>
      </div>
    </td>
    <td class="text-center">
      <span class="badge bg-secondary stock-badge">0</span>
    </td>
    <td>
      <input type="number" step="1" min="0" name="sell_price[]" class="form-control form-control-sm text-end price-input" value="0" oninput="recalculateTotals()" required>
    </td>
    <td>
      <input type="number" step="1" min="1" name="quantity[]" class="form-control form-control-sm text-center qty-input" value="1" oninput="recalculateTotals()" required>
    </td>
    <td class="text-end fw-bold row-total">0</td>
    <td class="text-center">
      <button type="button" class="btn btn-sm btn-outline-danger" onclick="removeSaleRow(this)" title="Remove">
        <i class="bi bi-x-lg"></i>
      </button>
    </td>
  `;
  tbody.appendChild(tr);

  if (focusInput) {
    const inp = tr.querySelector('.product-search-input');
    inp.focus();
    inp.scrollIntoView({ behavior: 'smooth', block: 'center' });
  }
}

function removeSaleRow(btn) {
  const rows = document.querySelectorAll('.sale-item-row');
  if (rows.length > 1) {
    btn.closest('tr').remove();
    recalculateTotals();
  } else {
    clearSelectedProduct(btn);
  }
}

document.getElementById('saleItemsBody').addEventListener('keydown', (event) => {
  if (event.key !== 'Enter' || event.defaultPrevented) return;

  const input = event.target;
  if (!(input instanceof HTMLInputElement)) return;

  if (input.classList.contains('product-search-input')) {
    const row = input.closest('tr');
    const hasProduct = row.querySelector('.product-id-input').value !== '';
    const isCustomEntry = document.getElementById('allowCustomItems').checked && input.value.trim() !== '';
    if (hasProduct || isCustomEntry) {
      event.preventDefault();
      const priceInput = row.querySelector('.price-input');
      priceInput.focus();
      priceInput.select();
    }
  } else if (input.classList.contains('price-input')) {
    event.preventDefault();
    const quantityInput = input.closest('tr').querySelector('.qty-input');
    quantityInput.focus();
    quantityInput.select();
  } else if (input.classList.contains('qty-input')) {
    event.preventDefault();
    const row = input.closest('tr');
    const nextRow = row.nextElementSibling;
    if (nextRow && nextRow.classList.contains('sale-item-row')) {
      nextRow.querySelector('.product-search-input').focus();
    } else {
      addSaleRow(true);
    }
  }
});

function handleProductSearch(inputEl) {
  const row = inputEl.closest('tr');
  const hiddenIdInput = row.querySelector('.product-id-input');
  const clearBtn = row.querySelector('.clear-product-btn');
  const suggestionBox = row.querySelector('.product-suggestions-list');
  const query = inputEl.value.trim();

  hiddenIdInput.value = '';
  inputEl.classList.remove('is-valid');
  clearBtn.classList.toggle('d-none', query === '');

  clearTimeout(searchDebounceTimer);

  if (query.length < 1) {
    suggestionBox.classList.add('d-none');
    suggestionBox.innerHTML = '';
    return;
  }

  searchDebounceTimer = setTimeout(() => {
    fetch(`cash_memo.php?ajax_search_product=${encodeURIComponent(query)}`)
      .then(res => res.json())
      .then(products => {
        renderSuggestions(row, products);
      })
      .catch(err => console.error('Search error:', err));
  }, 180);
}

function renderSuggestions(row, products) {
  const suggestionBox = row.querySelector('.product-suggestions-list');
  suggestionBox.innerHTML = '';

  if (!products || products.length === 0) {
    const customEnabled = document.getElementById('allowCustomItems').checked;
    suggestionBox.innerHTML = `<div class="p-2 text-muted small text-center">${customEnabled ? 'No in-stock match. This text can be sold as a custom item.' : 'No in-stock product found. Enable custom items to sell this entry.'}</div>`;
    suggestionBox.classList.remove('d-none');
    return;
  }

  products.forEach((prod, index) => {
    const item = document.createElement('div');
    item.className = 'product-suggestion-item' + (index === 0 ? ' active' : '');
    item.innerHTML = `
      <div>
        <div class="fw-semibold">${escapeHtml(prod.product_code)} - ${escapeHtml(prod.name)}</div>
        <small class="text-muted">${escapeHtml(prod.category_name)}</small>
      </div>
      <div class="text-end">
        <span class="badge bg-info text-dark">Stock: ${prod.stock}</span>
        <div class="small fw-bold text-success mt-1">${Math.round(prod.net_price)}</div>
      </div>
    `;
    item.addEventListener('mousedown', (e) => {
      e.preventDefault();
      selectProductForRow(row, prod);
    });
    suggestionBox.appendChild(item);
  });

  suggestionBox.classList.remove('d-none');
}

function handleSearchKeydown(event, inputEl) {
  const row = inputEl.closest('tr');
  const suggestionBox = row.querySelector('.product-suggestions-list');
  if (suggestionBox.classList.contains('d-none')) return;

  const items = suggestionBox.querySelectorAll('.product-suggestion-item');
  if (!items.length) return;

  let activeIdx = Array.from(items).findIndex(el => el.classList.contains('active'));

  if (event.key === 'ArrowDown') {
    event.preventDefault();
    items[activeIdx]?.classList.remove('active');
    activeIdx = (activeIdx + 1) % items.length;
    items[activeIdx].classList.add('active');
    items[activeIdx].scrollIntoView({ block: 'nearest' });
  } else if (event.key === 'ArrowUp') {
    event.preventDefault();
    items[activeIdx]?.classList.remove('active');
    activeIdx = (activeIdx - 1 + items.length) % items.length;
    items[activeIdx].classList.add('active');
    items[activeIdx].scrollIntoView({ block: 'nearest' });
  } else if (event.key === 'Enter') {
    event.preventDefault();
    if (activeIdx >= 0 && items[activeIdx]) {
      items[activeIdx].dispatchEvent(new MouseEvent('mousedown'));
    }
  } else if (event.key === 'Escape') {
    suggestionBox.classList.add('d-none');
  }
}

function selectProductForRow(row, prod) {
  const hiddenIdInput = row.querySelector('.product-id-input');
  const searchInput = row.querySelector('.product-search-input');
  const clearBtn = row.querySelector('.clear-product-btn');
  const suggestionBox = row.querySelector('.product-suggestions-list');
  const stockBadge = row.querySelector('.stock-badge');
  const priceInput = row.querySelector('.price-input');
  const qtyInput = row.querySelector('.qty-input');

  hiddenIdInput.value = prod.id;
  searchInput.value = `${prod.product_code} - ${prod.name}`;
  searchInput.classList.add('is-valid');
  clearBtn.classList.remove('d-none');
  suggestionBox.classList.add('d-none');
  suggestionBox.innerHTML = '';

  stockBadge.textContent = prod.stock;
  stockBadge.className = prod.stock > 0 ? 'badge bg-info text-dark stock-badge' : 'badge bg-danger stock-badge';

  priceInput.value = Math.round(prod.net_price);
  qtyInput.max = prod.stock > 0 ? prod.stock : 1;
  if (parseInt(qtyInput.value, 10) > prod.stock && prod.stock > 0) {
    qtyInput.value = prod.stock;
  }

  recalculateTotals();
  qtyInput.focus();
  qtyInput.select();
}

function clearSelectedProduct(btn) {
  const row = btn.closest('tr');
  row.querySelector('.product-id-input').value = '';
  const searchInput = row.querySelector('.product-search-input');
  searchInput.value = '';
  searchInput.classList.remove('is-valid');
  row.querySelector('.clear-product-btn').classList.add('d-none');
  const suggestionBox = row.querySelector('.product-suggestions-list');
  suggestionBox.classList.add('d-none');
  suggestionBox.innerHTML = '';

  const stockBadge = row.querySelector('.stock-badge');
  stockBadge.textContent = '0';
  stockBadge.className = 'badge bg-secondary stock-badge';
  row.querySelector('.price-input').value = '0';
  row.querySelector('.qty-input').value = '1';
  recalculateTotals();
  searchInput.focus();
}

function onPaidAmountChange() {
  paidManuallyEdited = true;
  updateDueState();
}

function updateDueState() {
  const grandTotal = parseInt(document.getElementById('grandTotalDisplay').textContent, 10) || 0;
  const paidInput = document.getElementById('paidAmountInput');
  const paidAmount = Math.max(0, Math.round(parseFloat(paidInput.value) || 0));
  const dueAmount = Math.max(0, grandTotal - paidAmount);

  const dueRow = document.getElementById('dueAmountRow');
  const dueDisplay = document.getElementById('dueAmountDisplay');
  const customerInput = document.getElementById('customerNameInput');
  const requiredStar = document.getElementById('customerRequiredStar');

  dueDisplay.textContent = dueAmount;

  if (dueAmount > 0) {
    dueRow.classList.remove('d-none');
    requiredStar.classList.remove('d-none');
    customerInput.required = true;
    customerInput.classList.add('border-danger');
    customerInput.placeholder = 'কাস্টমারের নাম লিখুন (বাকির জন্য আবশ্যক)';
  } else {
    dueRow.classList.add('d-none');
    requiredStar.classList.add('d-none');
    customerInput.required = false;
    customerInput.classList.remove('border-danger');
    customerInput.placeholder = 'Walk-in Customer';
  }
}

function validateSaleForm() {
  const rows = document.querySelectorAll('.sale-item-row');
  let validCount = 0;
  const customEnabled = document.getElementById('allowCustomItems').checked;

  for (const row of rows) {
    const pid = row.querySelector('.product-id-input').value.trim();
    const text = row.querySelector('.product-search-input').value.trim();
    if (text !== '' && pid === '' && !customEnabled) {
      alert('Please select a product from the suggestion list for: "' + text + '"');
      row.querySelector('.product-search-input').focus();
      return false;
    }
    if (pid !== '' || (customEnabled && text !== '')) {
      validCount++;
    }
  }

  if (validCount === 0) {
    alert(customEnabled ? 'Please enter at least one item.' : 'Please search and select at least one product.');
    document.querySelector('.product-search-input')?.focus();
    return false;
  }

  const grandTotal = parseInt(document.getElementById('grandTotalDisplay').textContent, 10) || 0;
  const paidAmount = Math.max(0, Math.round(parseFloat(document.getElementById('paidAmountInput').value) || 0));

  if (paidAmount > grandTotal) {
    alert('Paid Amount (' + paidAmount + ') cannot be greater than Grand Total (' + grandTotal + ').');
    document.getElementById('paidAmountInput').focus();
    return false;
  }

  const dueAmount = grandTotal - paidAmount;
  const customerName = document.getElementById('customerNameInput').value.trim();

  if (dueAmount > 0 && (customerName === '' || customerName.toLowerCase() === 'walk-in customer')) {
    alert('বাকি (' + dueAmount + ' টাকা) থাকলে অবশ্যই কাস্টমারের নাম লিখতে হবে!');
    document.getElementById('customerNameInput').focus();
    return false;
  }

  return true;
}

document.addEventListener('click', (e) => {
  if (!e.target.closest('.product-autocomplete-wrapper')) {
    document.querySelectorAll('.product-suggestions-list').forEach(box => {
      box.classList.add('d-none');
    });
  }
});

document.getElementById('allowCustomItems').addEventListener('change', function () {
  document.querySelectorAll('.product-search-input').forEach(input => {
    input.placeholder = this.checked
      ? 'Select a suggestion or enter a custom item name...'
      : 'Type code or name (e.g. lungi-005 or Upohar)...';
  });
});

function escapeHtml(str) {
  return String(str ?? '')
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;');
}

function recalculateTotals() {
  let subTotal = 0;
  document.querySelectorAll('.sale-item-row').forEach(row => {
    const price = Math.round(parseFloat(row.querySelector('.price-input').value) || 0);
    const qty = parseInt(row.querySelector('.qty-input').value, 10) || 0;
    const lineTotal = Math.round(price * qty);
    row.querySelector('.row-total').textContent = lineTotal;
    subTotal += lineTotal;
  });

  const discount = Math.round(parseFloat(document.getElementById('discountInput').value) || 0);
  const grandTotal = Math.max(0, subTotal - discount);

  document.getElementById('subTotalDisplay').textContent = subTotal;
  document.getElementById('grandTotalDisplay').textContent = grandTotal;

  const paidInput = document.getElementById('paidAmountInput');
  if (!paidManuallyEdited) {
    paidInput.value = grandTotal;
  }
  paidInput.max = grandTotal;

  updateDueState();
}
</script>

<?php include_once 'includes/footer.php'; ?>