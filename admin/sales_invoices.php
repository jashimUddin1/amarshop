<?php
require_once 'auth/config.php';
require_admin();

// Handle Cancel/Delete Sale (Restores Stock)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'delete_sale') {
    try {
        $sale_id = (int)($_POST['sale_id'] ?? 0);
        if ($sale_id <= 0) {
            throw new RuntimeException("Invalid sale ID.");
        }

        $pdo->beginTransaction();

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

$where_sql = "";
$params = [];
if ($filter_date !== '') {
    $where_sql = "WHERE DATE(s.created_at) = :filter_date";
    $params['filter_date'] = $filter_date;
}

$sales_stmt = $pdo->prepare("
    SELECT 
        s.*,
        COALESCE(SUM(si.quantity), 0) AS total_qty,
        COALESCE(SUM((si.sell_price - si.purchase_price) * si.quantity), 0) - s.discount_amount AS net_profit,
        GROUP_CONCAT(CONCAT(si.product_name, ' (', si.quantity, ')') SEPARATOR ', ') AS items_summary
    FROM sales s
    LEFT JOIN sale_items si ON si.sale_id = s.id
    {$where_sql}
    GROUP BY s.id
    ORDER BY s.id DESC
");
$sales_stmt->execute($params);
$sales_list = $sales_stmt->fetchAll(PDO::FETCH_ASSOC);

$sale_items_map = [];
if (!empty($sales_list)) {
    $sale_ids = array_column($sales_list, 'id');
    $placeholders = implode(',', array_fill(0, count($sale_ids), '?'));
    $items_q = $pdo->prepare("SELECT * FROM sale_items WHERE sale_id IN ({$placeholders}) ORDER BY id ASC");
    $items_q->execute($sale_ids);
    foreach ($items_q->fetchAll(PDO::FETCH_ASSOC) as $item) {
        $sale_items_map[(int)$item['sale_id']][] = $item;
    }
}

$total_qty_sum = 0;
$total_sales_sum = 0;
$total_paid_sum = 0;
$total_due_sum = 0;
$total_profit_sum = 0;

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
@media print {
  body * {
    visibility: hidden;
  }
  #printableInvoiceArea, #printableInvoiceArea * {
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
    <div class="d-flex justify-content-between align-items-center gap-2 flex-wrap mb-3">
      <a href="sales_manage.php" class="btn btn-success">
        <i class="bi bi-cart-plus"></i> New Sale
      </a>
      <h2 class="h3 mb-0 text-center flex-grow-1">Sales Invoices</h2>
      <a href="due_management.php" class="btn btn-danger">
        <i class="bi bi-journal-text"></i> Baki List
      </a>
    </div>

    <!-- Filter & Search Bar -->
    <div class="card border-0 shadow-sm mb-3">
      <div class="card-body py-3">
        <div class="row g-2 align-items-center">
          <div class="col-md-4">
            <input
              type="search"
              id="invoiceSearchInput"
              class="form-control"
              placeholder="Search invoice, customer, phone, item..."
              oninput="filterInvoiceRows()"
            >
          </div>
          <div class="col-md-5">
            <form method="GET" action="sales_invoices.php" class="d-flex gap-2">
              <input type="date" name="date" class="form-control" value="<?= htmlspecialchars($filter_date); ?>">
              <button type="submit" class="btn btn-outline-primary">Filter</button>
              <?php if ($filter_date !== ''): ?>
                <a href="sales_invoices.php" class="btn btn-outline-secondary">Reset</a>
              <?php endif; ?>
            </form>
          </div>
          <div class="col-md-3 text-md-end">
            <span class="badge bg-primary fs-6">Invoices: <?= count($sales_list); ?></span>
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

  <!-- Invoices Table -->
  <div class="card border-0 shadow-sm">
    <div class="card-body p-0">
      <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
          <thead class="table-success">
            <tr>
              <th>Invoice No</th>
              <th>Date & Time</th>
              <th>Customer</th>
              <th>Sold Items</th>
              <th class="text-center">Qty</th>
              <th class="text-end">Total</th>
              <th class="text-end">Paid</th>
              <th class="text-end">Due</th>
              <th class="text-end">Profit</th>
              <th class="text-end">Actions</th>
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
                  $search_data = strtolower(implode(' ', [
                      $sale['invoice_no'],
                      $sale['customer_name'],
                      $sale['customer_phone'] ?? '',
                      $sale['items_summary'] ?? '',
                      $sale['note'] ?? ''
                  ]));
                  $invoice_payload = htmlspecialchars(json_encode([
                      'invoice_no'      => $sale['invoice_no'],
                      'date'            => date('d M Y, h:i A', strtotime($sale['created_at'])),
                      'customer_name'   => $sale['customer_name'],
                      'customer_phone'  => $sale['customer_phone'] ?? '',
                      'note'            => $sale['note'] ?? '',
                      'sub_total'       => number_format((int)round((float)$sale['sub_total']), 0),
                      'discount_amount' => number_format((int)round((float)$sale['discount_amount']), 0),
                      'grand_total'     => number_format($gt, 0),
                      'paid_amount'     => number_format($paid, 0),
                      'due_amount'      => number_format($due, 0),
                      'items'           => $sale_items_map[$sid] ?? [],
                  ]), ENT_QUOTES, 'UTF-8');
                ?>
                <tr class="invoice-row" data-search="<?= htmlspecialchars($search_data, ENT_QUOTES); ?>">
                  <td class="fw-semibold text-primary"><?= htmlspecialchars($sale['invoice_no']); ?></td>
                  <td class="small"><?= date('d M Y, h:i A', strtotime($sale['created_at'])); ?></td>
                  <td>
                    <div class="fw-semibold"><?= htmlspecialchars($sale['customer_name']); ?></div>
                    <?php if (!empty($sale['customer_phone'])): ?>
                      <small class="text-muted"><?= htmlspecialchars($sale['customer_phone']); ?></small>
                    <?php endif; ?>
                  </td>
                  <td class="small"><?= htmlspecialchars($sale['items_summary'] ?? ''); ?></td>
                  <td class="text-center fw-semibold"><?= (int)$sale['total_qty']; ?></td>
                  <td class="text-end fw-bold"><?= number_format($gt, 0); ?></td>
                  <td class="text-end text-success fw-semibold"><?= number_format($paid, 0); ?></td>
                  <td class="text-end fw-bold <?= $due > 0 ? 'text-danger' : 'text-muted'; ?>">
                    <?= number_format($due, 0); ?>
                  </td>
                  <td class="text-end fw-semibold"><?= number_format($profit, 0); ?></td>
                  <td class="text-end text-nowrap">
                    <button
                      type="button"
                      class="btn btn-sm btn-outline-info me-1"
                      data-invoice="<?= $invoice_payload; ?>"
                      onclick="openInvoiceModal(this)"
                      title="View & Print Invoice"
                    >
                      <i class="bi bi-printer"></i> View
                    </button>
                    <form method="POST" action="sales_invoices.php" class="d-inline" onsubmit="return confirm('Delete this invoice? Sold stock will be added back to products.');">
                      <input type="hidden" name="action" value="delete_sale">
                      <input type="hidden" name="sale_id" value="<?= $sid; ?>">
                      <button type="submit" class="btn btn-sm btn-outline-danger" title="Delete & Restore Stock">
                        <i class="bi bi-trash"></i>
                      </button>
                    </form>
                  </td>
                </tr>
              <?php endforeach; ?>
              <tr id="invoiceEmptyRow" class="d-none">
                <td colspan="10" class="text-center text-muted py-4">No matching invoices found.</td>
              </tr>
            <?php else: ?>
              <tr>
                <td colspan="10" class="text-center text-muted py-4">No sales invoices found.</td>
              </tr>
            <?php endif; ?>
          </tbody>
          <tfoot class="fw-bold border-top-2">
            <tr>
              <td colspan="4" class="text-end">Total:</td>
              <td class="text-center text-primary"><?= number_format($total_qty_sum); ?></td>
              <td class="text-end"><?= number_format($total_sales_sum, 0); ?></td>
              <td class="text-end text-success"><?= number_format($total_paid_sum, 0); ?></td>
              <td class="text-end text-danger"><?= number_format($total_due_sum, 0); ?></td>
              <td class="text-end"><?= number_format($total_profit_sum, 0); ?></td>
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
  <div class="modal-dialog modal-lg">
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

<script>
function filterInvoiceRows() {
  const query = document.getElementById('invoiceSearchInput').value.trim().toLowerCase();
  const rows = document.querySelectorAll('.invoice-row');
  const emptyRow = document.getElementById('invoiceEmptyRow');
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
}

function openInvoiceModal(btn) {
  const data = JSON.parse(btn.dataset.invoice);
  document.getElementById('modalInvoiceNo').textContent = data.invoice_no;
  document.getElementById('modalInvoiceDate').textContent = data.date;
  document.getElementById('modalCustomerName').textContent = data.customer_name || 'Walk-in Customer';
  document.getElementById('modalCustomerPhone').textContent = data.customer_phone || '';
  document.getElementById('modalInvoiceNote').textContent = data.note || 'N/A';
  document.getElementById('modalSubTotal').textContent = data.sub_total;
  document.getElementById('modalDiscount').textContent = data.discount_amount;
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

  const modalEl = document.getElementById('invoiceModal');
  const modal = new bootstrap.Modal(modalEl);
  modal.show();
}

function escapeHtml(str) {
  return String(str ?? '')
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;');
}
</script>

<?php include_once 'includes/footer.php'; ?>