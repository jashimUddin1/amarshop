<?php
require_once 'auth/config.php';
require_once __DIR__ . '/../core/sales_admin.php';
require_admin();
ensure_sales_return_tables($pdo);

$customer_phone = is_string($_GET['phone'] ?? null) ? trim($_GET['phone']) : '';
$customer_name = is_string($_GET['name'] ?? null) ? trim($_GET['name']) : '';
$invoice_sort = is_string($_GET['sort'] ?? null) && $_GET['sort'] === 'asc' ? 'asc' : 'desc';
if ($customer_phone === '' && $customer_name === '') {
    http_response_code(400);
    exit('A customer is required.');
}

if ($customer_phone !== '') {
    $customer_condition = "LOWER(TRIM(COALESCE(s.customer_phone, ''))) = LOWER(:customer_phone)";
    $customer_params = [':customer_phone' => $customer_phone];
} else {
    $customer_condition = "LOWER(TRIM(COALESCE(s.customer_name, ''))) = LOWER(:customer_name)
        AND (s.customer_phone IS NULL OR TRIM(s.customer_phone) = '')";
    $customer_params = [':customer_name' => $customer_name];
}

$sales_stmt = $pdo->prepare("
    SELECT
        s.*,
        COALESCE(dp.collected_amount, 0) AS collected_amount,
        COALESCE(sr.returned_amount, 0) AS returned_amount,
        COALESCE(sr.refunded_amount, 0) AS refunded_amount,
        GROUP_CONCAT(CONCAT(si.product_name, ' (', si.quantity, ')') SEPARATOR ', ') AS items_summary
    FROM sales s
    LEFT JOIN (
        SELECT sale_id, SUM(paid_amount) AS collected_amount
        FROM due_payments
        GROUP BY sale_id
    ) dp ON dp.sale_id = s.id
    LEFT JOIN (
        SELECT sale_id, SUM(total_amount) AS returned_amount, SUM(refunded_amount) AS refunded_amount
        FROM sales_returns
        GROUP BY sale_id
    ) sr ON sr.sale_id = s.id
    LEFT JOIN sale_items si ON si.sale_id = s.id
    WHERE {$customer_condition}
    GROUP BY s.id
    ORDER BY s.created_at ASC, s.id ASC
");
$sales_stmt->execute($customer_params);
$customer_sales = $sales_stmt->fetchAll(PDO::FETCH_ASSOC);
if (!$customer_sales) {
    http_response_code(404);
    exit('Customer ledger not found.');
}

$latest_sale = $customer_sales[count($customer_sales) - 1];
$display_name = trim((string)$latest_sale['customer_name']);
if ($display_name === '') {
    $display_name = $customer_name !== '' ? $customer_name : 'Walk-in Customer';
}
$display_phone = $customer_phone !== ''
    ? $customer_phone
    : trim((string)$latest_sale['customer_phone']);

$sale_ids = array_map(static function (array $sale): int {
    return (int)$sale['id'];
}, $customer_sales);
$sale_placeholders = implode(',', array_fill(0, count($sale_ids), '?'));
$items_stmt = $pdo->prepare("
    SELECT sale_id, product_name, quantity
    FROM sale_items
    WHERE sale_id IN ({$sale_placeholders})
    ORDER BY id ASC
");
$items_stmt->execute($sale_ids);
$sale_items_map = [];
foreach ($items_stmt->fetchAll(PDO::FETCH_ASSOC) as $item) {
    $sale_items_map[(int)$item['sale_id']][] = [
        'name' => (string)$item['product_name'],
        'quantity' => (int)$item['quantity'],
    ];
}

$return_items_stmt = $pdo->prepare("
    SELECT sr.sale_id, sr.return_code, sr.created_at, sri.quantity, sri.line_total,
        si.product_name, si.product_code
    FROM sales_returns sr
    JOIN sales_return_items sri ON sri.return_id = sr.id
    JOIN sale_items si ON si.id = sri.sale_item_id
    WHERE sr.sale_id IN ({$sale_placeholders})
    ORDER BY sr.created_at, sr.id, sri.id
");
$return_items_stmt->execute($sale_ids);
$sale_returns_map = [];
foreach ($return_items_stmt->fetchAll(PDO::FETCH_ASSOC) as $return_item) {
    $sale_returns_map[(int)$return_item['sale_id']][] = [
        'return_code' => (string)$return_item['return_code'],
        'date' => date('d M Y, h:i A', strtotime((string)$return_item['created_at'])),
        'name' => (string)$return_item['product_name'],
        'code' => (string)$return_item['product_code'],
        'quantity' => (int)$return_item['quantity'],
        'amount' => (int)round((float)$return_item['line_total']),
    ];
}

usort($customer_sales, static function (array $left, array $right) use ($invoice_sort): int {
    $date_order = strcmp((string)$left['created_at'], (string)$right['created_at']);
    if ($date_order === 0) {
        $date_order = (int)$left['id'] <=> (int)$right['id'];
    }
    return $invoice_sort === 'desc' ? -$date_order : $date_order;
});

$payment_stmt = $pdo->prepare("
    SELECT dp.*, s.invoice_no
    FROM due_payments dp
    JOIN sales s ON s.id = dp.sale_id
    WHERE {$customer_condition}
    ORDER BY dp.created_at, dp.id
");
$payment_stmt->execute($customer_params);
$payments = $payment_stmt->fetchAll(PDO::FETCH_ASSOC);

$return_stmt = $pdo->prepare("
    SELECT sr.*, s.invoice_no
    FROM sales_returns sr
    JOIN sales s ON s.id = sr.sale_id
    WHERE {$customer_condition}
    ORDER BY sr.created_at, sr.id
");
$return_stmt->execute($customer_params);
$returns = $return_stmt->fetchAll(PDO::FETCH_ASSOC);

$events = [];
$sequence = 0;
$current_due_total = 0.0;
foreach ($customer_sales as $sale) {
    $current_due = (float)$sale['due_amount'];
    $current_due_total += $current_due;

    $original_total = (float)$sale['grand_total'] + (float)$sale['returned_amount'];
    $initial_paid = max(
        0.0,
        min(
            $original_total,
            (float)$sale['paid_amount'] + (float)$sale['refunded_amount'] - (float)$sale['collected_amount']
        )
    );
    $description = 'Invoice ' . (string)$sale['invoice_no'];
    if (!empty($sale['items_summary'])) {
        $description .= ' — ' . (string)$sale['items_summary'];
    }
    $events[] = [
        'date' => (string)$sale['created_at'],
        'order' => 0,
        'sequence' => $sequence++,
        'description' => $description,
        'debit' => $original_total,
        'credit' => $initial_paid,
    ];
}
foreach ($payments as $payment) {
    $events[] = [
        'date' => (string)$payment['created_at'],
        'order' => 1,
        'sequence' => $sequence++,
        'description' => 'Payment received — ' . (string)$payment['invoice_no'] .
            (!empty($payment['note']) ? ' (' . (string)$payment['note'] . ')' : ''),
        'debit' => 0.0,
        'credit' => (float)$payment['paid_amount'],
    ];
}
foreach ($returns as $return) {
    $events[] = [
        'date' => (string)$return['created_at'],
        'order' => 2,
        'sequence' => $sequence++,
        'description' => 'Sales return ' . (string)$return['return_code'] . ' — ' . (string)$return['invoice_no'],
        'debit' => (float)$return['refunded_amount'],
        'credit' => (float)$return['total_amount'],
    ];
}
usort($events, static function (array $left, array $right): int {
    $date_order = strcmp($left['date'], $right['date']);
    if ($date_order !== 0) {
        return $date_order;
    }
    $type_order = $left['order'] <=> $right['order'];
    return $type_order !== 0 ? $type_order : $left['sequence'] <=> $right['sequence'];
});
$running_balance = 0.0;
foreach ($events as &$event) {
    $running_balance += $event['debit'] - $event['credit'];
    $event['balance'] = $running_balance;
}
unset($event);
$events = $invoice_sort === 'desc' ? array_reverse($events) : $events;
$customer_ledger_url = 'due_ledger.php?' . ($display_phone !== ''
    ? 'phone=' . rawurlencode($display_phone)
    : 'name=' . rawurlencode($display_name));

$page_title = 'Customer Baki Khata';
$current_page = 'baki_list';
include_once 'includes/header.php';
?>
<style>
.due-ledger-page-scroll {
  flex: 1 1 auto;
  min-height: 0;
  overflow-y: auto;
  overflow-x: hidden;
  padding-bottom: 80px;
}
.due-ledger-table th,
.due-ledger-table td {
  border-color: var(--bs-border-color);
}
.due-invoice-table:not(.show-date-column) [data-column="date"],
.due-invoice-table:not(.show-time-column) [data-column="time"],
.due-invoice-table:not(.show-items-column) [data-column="items"],
.due-invoice-table:not(.show-total-column) [data-column="total"],
.due-invoice-table:not(.show-paid-column) [data-column="paid"] {
  display: none;
}
</style>

<div class="due-ledger-page-scroll px-2">
  <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 py-3">
    <div>
      <a href="due_management.php" class="btn btn-sm btn-outline-secondary mb-2"><i class="bi bi-arrow-left"></i> Back to Baki List</a>
      <h1 class="h4 mb-1 fw-bold"><?= htmlspecialchars($display_name, ENT_QUOTES, 'UTF-8'); ?> — Baki Khata</h1>
      <?php if ($display_phone !== ''): ?>
        <div class="text-muted"><i class="bi bi-telephone"></i> <?= htmlspecialchars($display_phone, ENT_QUOTES, 'UTF-8'); ?></div>
      <?php endif; ?>
    </div>
    <div class="text-end">
      <div class="small text-muted">Current Baki</div>
      <div class="h4 text-danger fw-bold mb-0">৳<?= number_format($current_due_total, 0); ?></div>
    </div>
  </div>

  <?php if (isset($_SESSION['success'])): ?>
    <div class="alert alert-success alert-dismissible fade show" role="alert">
      <?= htmlspecialchars($_SESSION['success'], ENT_QUOTES, 'UTF-8'); unset($_SESSION['success']); ?>
      <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
    </div>
  <?php endif; ?>
  <?php if (isset($_SESSION['error'])): ?>
    <div class="alert alert-danger alert-dismissible fade show" role="alert">
      <?= htmlspecialchars($_SESSION['error'], ENT_QUOTES, 'UTF-8'); unset($_SESSION['error']); ?>
      <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
    </div>
  <?php endif; ?>

  <?php if ($customer_sales): ?>
    <div class="card border-0 shadow-sm mb-3">
      <div class="card-header fw-semibold d-flex flex-wrap justify-content-between align-items-center gap-2">
        <span><i class="bi bi-receipt"></i> Customer Invoices</span>
        <div class="d-flex align-items-center gap-2">
          <div class="dropdown">
            <button type="button" class="btn btn-sm btn-outline-secondary dropdown-toggle" data-bs-toggle="dropdown" aria-expanded="false">
              <i class="bi bi-layout-three-columns me-1"></i> Columns
            </button>
            <ul class="dropdown-menu dropdown-menu-end">
              <?php foreach (['date' => 'Date', 'time' => 'Time', 'items' => 'Items', 'total' => 'Total', 'paid' => 'Paid'] as $column_key => $column_label): ?>
                <li>
                  <label class="dropdown-item d-flex align-items-center gap-2" for="dueInvoiceColumn<?= ucfirst($column_key); ?>">
                    <input class="form-check-input m-0 due-invoice-column-toggle" type="checkbox" id="dueInvoiceColumn<?= ucfirst($column_key); ?>" data-invoice-column-toggle="<?= $column_key; ?>">
                    <?= htmlspecialchars($column_label, ENT_QUOTES, 'UTF-8'); ?>
                  </label>
                </li>
              <?php endforeach; ?>
            </ul>
          </div>
          <div class="dropdown">
            <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-toggle="dropdown" aria-expanded="false" aria-label="Customer options" title="Customer options">
              <i class="bi bi-three-dots-vertical"></i>
            </button>
            <ul class="dropdown-menu dropdown-menu-end">
              <li><button type="button" class="dropdown-item" id="copyCustomerName"><i class="bi bi-copy me-2"></i>Copy customer name</button></li>
            </ul>
          </div>
          <div class="dropdown">
            <button type="button" class="btn btn-sm btn-outline-secondary dropdown-toggle" data-bs-toggle="dropdown" aria-expanded="false">
              <i class="bi bi-sort-down me-1"></i><?= $invoice_sort === 'desc' ? 'Newest first' : 'Oldest first'; ?>
            </button>
            <ul class="dropdown-menu dropdown-menu-end">
              <li><a class="dropdown-item <?= $invoice_sort === 'desc' ? 'active' : ''; ?>" href="<?= htmlspecialchars($customer_ledger_url . '&sort=desc', ENT_QUOTES, 'UTF-8'); ?>">Newest first</a></li>
              <li><a class="dropdown-item <?= $invoice_sort === 'asc' ? 'active' : ''; ?>" href="<?= htmlspecialchars($customer_ledger_url . '&sort=asc', ENT_QUOTES, 'UTF-8'); ?>">Oldest first</a></li>
            </ul>
          </div>
        </div>
      </div>
      <div class="table-responsive">
        <table class="table table-sm table-hover align-middle mb-0 due-invoice-table" id="dueInvoiceTable">
          <thead><tr><th>Invoice</th><th data-column="date">Date</th><th data-column="time">Time</th><th class="text-center" data-column="items">Items</th><th class="text-end" data-column="total">Total</th><th class="text-end" data-column="paid">Paid</th><th class="text-end">Due</th><th class="text-end">Actions</th></tr></thead>
          <tbody>
            <?php foreach ($customer_sales as $sale): ?>
              <?php
                $return_url = 'sale_returns.php?sale_id=' . (int)$sale['id'];
                $return_url .= $display_phone !== ''
                    ? '&ledger_phone=' . rawurlencode($display_phone)
                    : '&ledger_name=' . rawurlencode($display_name);
                $sale_items = $sale_items_map[(int)$sale['id']] ?? [];
                $sale_items_payload = htmlspecialchars(json_encode($sale_items), ENT_QUOTES, 'UTF-8');
                $sale_returns_payload = htmlspecialchars(json_encode($sale_returns_map[(int)$sale['id']] ?? []), ENT_QUOTES, 'UTF-8');
                $sale_item_quantity = array_sum(array_column($sale_items, 'quantity'));
              ?>
              <tr>
                <td class="fw-semibold text-primary"><?= htmlspecialchars((string)$sale['invoice_no'], ENT_QUOTES, 'UTF-8'); ?></td>
                <td class="small text-muted text-nowrap" data-column="date"><?= date('d M Y', strtotime((string)$sale['created_at'])); ?></td>
                <td class="small text-muted text-nowrap" data-column="time"><?= date('h:i A', strtotime((string)$sale['created_at'])); ?></td>
                <td class="text-center" data-column="items">
                  <?php if ($sale_items): ?>
                    <button type="button" class="btn btn-sm p-0" onclick="openLedgerInvoiceItems(this)" data-items="<?= $sale_items_payload; ?>" data-returns="<?= $sale_returns_payload; ?>" aria-label="Show items for invoice <?= htmlspecialchars((string)$sale['invoice_no'], ENT_QUOTES, 'UTF-8'); ?>" title="Show invoice items">
                      <span class="badge bg-secondary"><?= (int)$sale_item_quantity; ?></span>
                    </button>
                  <?php else: ?>
                    <span class="badge bg-secondary">0</span>
                  <?php endif; ?>
                </td>
                <td class="text-end fw-semibold" data-column="total">৳<?= number_format((float)$sale['grand_total'], 0); ?></td>
                <td class="text-end text-success fw-semibold" data-column="paid">৳<?= number_format((float)$sale['paid_amount'], 0); ?></td>
                <td class="text-end fw-bold text-danger">৳<?= number_format((float)$sale['due_amount'], 0); ?></td>
                <td class="text-end text-nowrap">
                  <?php if ((float)$sale['due_amount'] > 0): ?>
                    <button
                      type="button"
                      class="btn btn-sm btn-success"
                      data-sale-id="<?= (int)$sale['id']; ?>"
                      data-customer-name="<?= htmlspecialchars($display_name, ENT_QUOTES, 'UTF-8'); ?>"
                      data-invoice-no="<?= htmlspecialchars((string)$sale['invoice_no'], ENT_QUOTES, 'UTF-8'); ?>"
                      data-due-amount="<?= (int)round((float)$sale['due_amount']); ?>"
                      onclick="openCollectModal(this)"
                    ><i class="bi bi-cash-coin"></i> Collect Due</button>
                  <?php endif; ?>
                  <div class="dropdown d-inline-block">
                    <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-toggle="dropdown" aria-expanded="false" aria-label="More actions for invoice <?= htmlspecialchars((string)$sale['invoice_no'], ENT_QUOTES, 'UTF-8'); ?>" title="More actions">
                      <i class="bi bi-three-dots-vertical"></i>
                    </button>
                    <ul class="dropdown-menu dropdown-menu-end">
                      <li><a class="dropdown-item text-danger" href="<?= htmlspecialchars($return_url, ENT_QUOTES, 'UTF-8'); ?>"><i class="bi bi-arrow-counterclockwise me-2"></i>Return</a></li>
                    </ul>
                  </div>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
  <?php endif; ?>

  <div class="card border-0 shadow-sm mb-4">
    <div class="card-header fw-semibold"><i class="bi bi-journal-text"></i> Customer Ledger</div>
    <div class="table-responsive">
      <table class="table due-ledger-table align-middle mb-0">
        <thead class="table-light">
          <tr><th>Date</th><th>Details</th><th class="text-end">Debit</th><th class="text-end">Credit</th><th class="text-end">Balance</th></tr>
        </thead>
        <tbody>
          <?php foreach ($events as $event): ?>
            <tr>
              <td class="text-nowrap small"><?= date('d/m/Y', strtotime($event['date'])); ?><br><span class="text-muted"><?= date('h:i A', strtotime($event['date'])); ?></span></td>
              <td><?= htmlspecialchars($event['description'], ENT_QUOTES, 'UTF-8'); ?></td>
              <td class="text-end"><?= $event['debit'] > 0 ? number_format($event['debit'], 0) : '—'; ?></td>
              <td class="text-end text-success"><?= $event['credit'] > 0 ? number_format($event['credit'], 0) : '—'; ?></td>
              <td class="text-end fw-semibold <?= $event['balance'] > 0 ? 'text-danger' : 'text-success'; ?>"><?= number_format($event['balance'], 0); ?></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
        <tfoot class="fw-bold">
          <tr>
            <td colspan="4" class="text-end">Current Baki</td>
            <td class="text-end text-danger"><?= number_format($current_due_total, 0); ?></td>
          </tr>
        </tfoot>
      </table>
    </div>
  </div>
</div>

<div class="modal fade" id="ledgerInvoiceItemsModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-dialog-scrollable">
    <div class="modal-content">
      <div class="modal-header">
        <h2 class="modal-title h5">Invoice Items</h2>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body">
        <ul class="list-group list-group-flush" id="ledgerInvoiceItemsList"></ul>
      </div>
    </div>
  </div>
</div>

<div class="modal fade" id="collectDueModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog">
    <div class="modal-content">
      <form method="POST" action="due_management.php">
        <input type="hidden" name="action" value="collect_due">
        <input type="hidden" name="sale_id" id="modalSaleId" value="">
        <input type="hidden" name="return_customer_phone" value="<?= htmlspecialchars($display_phone, ENT_QUOTES, 'UTF-8'); ?>">
        <input type="hidden" name="return_customer_name" value="<?= htmlspecialchars($display_name, ENT_QUOTES, 'UTF-8'); ?>">
        <div class="modal-header bg-success text-white">
          <h2 class="modal-title h5"><i class="bi bi-cash-coin"></i> Collect Baki (Due)</h2>
          <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
        </div>
        <div class="modal-body">
          <div class="mb-2"><span class="text-muted small">Customer:</span> <strong id="modalDueCustomer"></strong></div>
          <div class="mb-3">
            <span class="text-muted small">Invoice:</span> <strong class="text-primary" id="modalDueInvoice"></strong>
            <span class="ms-3 text-muted small">Remaining Due:</span> <strong class="text-danger fs-5" id="modalRemainingDue">0</strong>
          </div>
          <div class="mb-3">
            <label class="form-label fw-semibold" for="modalCollectInput">Collect Amount <span class="text-danger">*</span></label>
            <input type="number" step="1" min="1" name="collect_amount" id="modalCollectInput" class="form-control form-control-lg fw-bold text-success" required>
          </div>
          <div class="mb-2">
            <label class="form-label" for="paymentNote">Note (Optional)</label>
            <input type="text" name="payment_note" id="paymentNote" class="form-control" placeholder="e.g. Cash / bKash / Partial payment">
          </div>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
          <button type="submit" class="btn btn-success fw-semibold">Confirm Payment</button>
        </div>
      </form>
    </div>
  </div>
</div>

<script>
const dueInvoiceTable = document.getElementById('dueInvoiceTable');
const dueInvoiceColumnToggles = document.querySelectorAll('.due-invoice-column-toggle');
const dueInvoiceColumns = ['date', 'time', 'items', 'total', 'paid'];

dueInvoiceColumns.forEach(column => {
  const savedVisibility = localStorage.getItem(`amarshop_due_invoice_${column}_visible`);
  const visible = savedVisibility === null || savedVisibility === 'true';
  dueInvoiceTable.classList.toggle(`show-${column}-column`, visible);
  dueInvoiceColumnToggles.forEach(toggle => {
    if (toggle.dataset.invoiceColumnToggle === column) {
      toggle.checked = visible;
    }
  });
});

dueInvoiceColumnToggles.forEach(toggle => {
  toggle.addEventListener('change', () => {
    const column = toggle.dataset.invoiceColumnToggle;
    const visible = toggle.checked;
    dueInvoiceTable.classList.toggle(`show-${column}-column`, visible);
    localStorage.setItem(`amarshop_due_invoice_${column}_visible`, String(visible));
  });
});

function openLedgerInvoiceItems(button) {
  const items = JSON.parse(button.dataset.items || '[]');
  const returns = JSON.parse(button.dataset.returns || '[]');
  const list = document.getElementById('ledgerInvoiceItemsList');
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
  let currentReturn = '';
  returns.forEach(item => {
    const returnKey = `${item.return_code} · ${item.date}`;
    if (returnKey !== currentReturn) {
      currentReturn = returnKey;
      const heading = document.createElement('li');
      heading.className = 'list-group-item fw-semibold text-danger bg-light';
      heading.textContent = `Return — ${returnKey}`;
      list.appendChild(heading);
    }
    const row = document.createElement('li');
    row.className = 'list-group-item d-flex justify-content-between gap-3 text-danger';
    const name = document.createElement('span');
    name.textContent = `${item.name} · ${item.code} — -${item.amount}`;
    const quantity = document.createElement('span');
    quantity.className = 'badge bg-danger rounded-pill';
    quantity.textContent = `-${item.quantity}`;
    row.append(name, quantity);
    list.appendChild(row);
  });
  bootstrap.Modal.getOrCreateInstance(document.getElementById('ledgerInvoiceItemsModal')).show();
}

document.getElementById('copyCustomerName')?.addEventListener('click', async () => {
  try {
    await navigator.clipboard.writeText(<?= json_encode($display_name, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>);
    if (typeof showAdminActionToast === 'function') {
      showAdminActionToast('Customer name copied.');
    }
  } catch (error) {
    console.error('Could not copy customer name:', error);
    alert('Could not copy the customer name. Please copy it manually.');
  }
});

function openCollectModal(button) {
  document.getElementById('modalSaleId').value = button.dataset.saleId;
  document.getElementById('modalDueCustomer').textContent = button.dataset.customerName;
  document.getElementById('modalDueInvoice').textContent = button.dataset.invoiceNo;
  document.getElementById('modalRemainingDue').textContent = button.dataset.dueAmount;

  const amountInput = document.getElementById('modalCollectInput');
  amountInput.max = button.dataset.dueAmount;
  amountInput.value = button.dataset.dueAmount;
  bootstrap.Modal.getOrCreateInstance(document.getElementById('collectDueModal')).show();
}
</script>

<?php include_once 'includes/footer.php'; ?>
