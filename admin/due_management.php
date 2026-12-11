<?php
require_once 'auth/config.php';
require_admin();

$page_title = "Baki (Due) Management";
$current_page = "baki_list";

// Handle Due Collection Payment
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'collect_due') {
    try {
        $sale_id     = (int)($_POST['sale_id'] ?? 0);
        $collect_amt = max(0, (int)round((float)($_POST['collect_amount'] ?? 0)));
        $note        = trim($_POST['payment_note'] ?? '');

        if ($sale_id <= 0 || $collect_amt <= 0) {
            throw new RuntimeException("Please enter a valid payment amount.");
        }

        $pdo->beginTransaction();

        $lock_stmt = $pdo->prepare("SELECT id, invoice_no, customer_name, customer_phone, grand_total, paid_amount, due_amount FROM sales WHERE id = :id FOR UPDATE");
        $lock_stmt->execute(['id' => $sale_id]);
        $sale = $lock_stmt->fetch(PDO::FETCH_ASSOC);

        if (!$sale) {
            throw new RuntimeException("Invoice not found.");
        }

        $current_due = (int)round((float)$sale['due_amount']);
        if ($current_due <= 0) {
            throw new RuntimeException("This invoice has no remaining due.");
        }

        if ($collect_amt > $current_due) {
            throw new RuntimeException("Collected amount ({$collect_amt}) cannot exceed remaining due ({$current_due}).");
        }

        $new_paid = (int)round((float)$sale['paid_amount']) + $collect_amt;
        $new_due  = $current_due - $collect_amt;

        $update_sale = $pdo->prepare("
            UPDATE sales 
            SET paid_amount = :paid_amount, due_amount = :due_amount 
            WHERE id = :id
        ");
        $update_sale->execute([
            'paid_amount' => $new_paid,
            'due_amount'  => $new_due,
            'id'          => $sale_id,
        ]);

        $created_by = $_SESSION['user_id'] ?? ($_SESSION['admin_id'] ?? null);
        $insert_log = $pdo->prepare("
            INSERT INTO due_payments (sale_id, customer_name, customer_phone, paid_amount, note, created_by, created_at)
            VALUES (:sale_id, :customer_name, :customer_phone, :paid_amount, :note, :created_by, :created_at)
        ");
        $insert_log->execute([
            'sale_id'        => $sale_id,
            'customer_name'  => $sale['customer_name'],
            'customer_phone' => $sale['customer_phone'],
            'paid_amount'    => $collect_amt,
            'note'           => $note,
            'created_by'     => $created_by,
            'created_at'     => date('Y-m-d H:i:s'),
        ]);

        $pdo->commit();
        $status_txt = $new_due === 0 ? "Full Due Cleared!" : "Remaining Due: {$new_due}";
        $_SESSION['success'] = "Collected {$collect_amt} from {$sale['customer_name']} ({$sale['invoice_no']}). {$status_txt}";
        header("Location: due_management.php");
        exit;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $_SESSION['error'] = $e->getMessage();
        header("Location: due_management.php");
        exit;
    }
}

// Fetch all pending due sales
$due_stmt = $pdo->query("
    SELECT 
        s.*,
        GROUP_CONCAT(CONCAT(si.product_name, ' (', si.quantity, ')') SEPARATOR ', ') AS items_summary
    FROM sales s
    LEFT JOIN sale_items si ON si.sale_id = s.id
    WHERE s.due_amount > 0
    GROUP BY s.id
    ORDER BY s.id DESC
");
$due_sales = $due_stmt->fetchAll(PDO::FETCH_ASSOC);

// Fetch recent due collection history
$history_stmt = $pdo->query("
    SELECT dp.*, s.invoice_no
    FROM due_payments dp
    JOIN sales s ON s.id = dp.sale_id
    ORDER BY dp.id DESC
    LIMIT 50
");
$payment_history = $history_stmt->fetchAll(PDO::FETCH_ASSOC);

$total_due_sum = 0;
$due_customer_keys = [];
foreach ($due_sales as $ds) {
    $total_due_sum += (int)round((float)$ds['due_amount']);
    $customer_phone = trim((string)($ds['customer_phone'] ?? ''));
    $customer_name = strtolower(trim((string)($ds['customer_name'] ?? '')));
    $customer_key = $customer_phone !== '' ? 'phone:' . $customer_phone : 'name:' . $customer_name;
    $due_customer_keys[$customer_key] = true;
}
$due_customer_count = count($due_customer_keys);

$total_collected_sum = (int)round((float)$pdo->query("SELECT COALESCE(SUM(paid_amount), 0) FROM due_payments")->fetchColumn());

include_once 'includes/header.php';
?>

<style>
.due-page-scroll-container {
  height: calc(100vh - 75px);
  overflow-y: auto;
  overflow-x: hidden;
  padding-bottom: 80px;
}
</style>

<div class="due-page-scroll-container px-2">
  <div class="my-3">
    <div class="d-flex justify-content-between align-items-center gap-2 flex-wrap mb-3">
      <a href="sales_manage.php" class="btn btn-success">
        <i class="bi bi-cart-plus"></i> New Sale
      </a>
      <h2 class="h3 mb-0 text-center flex-grow-1">Baki (Due) Management</h2>
      <a href="sales_invoices.php" class="btn btn-outline-primary">
        <i class="bi bi-receipt"></i> All Invoices
      </a>
    </div>

    <!-- Summary Cards -->
    <div class="row g-3 mb-3">
      <div class="col-md-3">
        <div class="card border-0 shadow-sm">
          <div class="card-body py-3">
            <div class="text-muted small">Total Baki (Receivable)</div>
            <div class="fs-4 fw-bold text-danger"><?= number_format($total_due_sum, 0); ?></div>
          </div>
        </div>
      </div>
      <div class="col-md-3">
        <div class="card border-0 shadow-sm">
          <div class="card-body py-3">
            <div class="text-muted small">Customers with Due</div>
            <div class="fs-4 fw-bold text-danger"><?= number_format($due_customer_count); ?></div>
          </div>
        </div>
      </div>
      <div class="col-md-3">
        <div class="card border-0 shadow-sm">
          <div class="card-body py-3">
            <div class="text-muted small">Pending Due Invoices</div>
            <div class="fs-4 fw-bold text-warning"><?= count($due_sales); ?></div>
          </div>
        </div>
      </div>
      <div class="col-md-3">
        <div class="card border-0 shadow-sm">
          <div class="card-body py-3">
            <div class="text-muted small">Total Baki Collected</div>
            <div class="fs-4 fw-bold text-success"><?= number_format($total_collected_sum, 0); ?></div>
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

  <!-- Pending Due List Table -->
  <div class="card border-0 shadow-sm mb-4">
    <div class="card-header bg-danger text-white d-flex justify-content-between align-items-center flex-wrap gap-2">
      <span class="fw-semibold"><i class="bi bi-exclamation-circle"></i> Pending Baki List</span>
      <input
        type="search"
        id="dueSearchInput"
        class="form-control form-control-sm"
        style="width: min(18rem, 100%);"
        placeholder="Search customer, phone, invoice..."
        oninput="filterDueRows()"
      >
    </div>
    <div class="card-body p-0">
      <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
          <thead>
            <tr>
              <th>Customer Name</th>
              <th>Invoice & Date</th>
              <th>Items</th>
              <th class="text-end">Total Bill</th>
              <th class="text-end">Paid</th>
              <th class="text-end">Baki (Due)</th>
              <th class="text-end">Action</th>
            </tr>
          </thead>
          <tbody>
            <?php if (!empty($due_sales)): ?>
              <?php foreach ($due_sales as $ds): ?>
                <?php
                  $sid         = (int)$ds['id'];
                  $grand_total = (int)round((float)$ds['grand_total']);
                  $paid_amount = (int)round((float)$ds['paid_amount']);
                  $due_amount  = (int)round((float)$ds['due_amount']);
                  $search_blob = strtolower(implode(' ', [
                      $ds['customer_name'],
                      $ds['customer_phone'] ?? '',
                      $ds['invoice_no'],
                      $ds['items_summary'] ?? ''
                  ]));
                ?>
                <tr class="due-row" data-search="<?= htmlspecialchars($search_blob, ENT_QUOTES); ?>">
                  <td>
                    <div class="fw-bold"><?= htmlspecialchars($ds['customer_name']); ?></div>
                    <?php if (!empty($ds['customer_phone'])): ?>
                      <small class="text-muted"><i class="bi bi-telephone"></i> <?= htmlspecialchars($ds['customer_phone']); ?></small>
                    <?php endif; ?>
                  </td>
                  <td>
                    <div class="fw-semibold text-primary"><?= htmlspecialchars($ds['invoice_no']); ?></div>
                    <small class="text-muted"><?= date('d M Y, h:i A', strtotime($ds['created_at'])); ?></small>
                  </td>
                  <td class="small"><?= htmlspecialchars($ds['items_summary'] ?? ''); ?></td>
                  <td class="text-end fw-semibold"><?= number_format($grand_total, 0); ?></td>
                  <td class="text-end text-success"><?= number_format($paid_amount, 0); ?></td>
                  <td class="text-end fw-bold text-danger fs-6"><?= number_format($due_amount, 0); ?></td>
                  <td class="text-end">
                    <button
                      type="button"
                      class="btn btn-sm btn-success"
                      onclick="openCollectModal(<?= $sid; ?>, '<?= htmlspecialchars(addslashes($ds['customer_name']), ENT_QUOTES); ?>', '<?= htmlspecialchars($ds['invoice_no'], ENT_QUOTES); ?>', <?= $due_amount; ?>)"
                    >
                      <i class="bi bi-cash-coin"></i> Collect Due
                    </button>
                  </td>
                </tr>
              <?php endforeach; ?>
              <tr id="dueEmptyRow" class="d-none">
                <td colspan="7" class="text-center text-muted py-4">No matching due records found.</td>
              </tr>
            <?php else: ?>
              <tr>
                <td colspan="7" class="text-center text-muted py-4">কোনো বাকি নেই! সব কাস্টমারের হিসাব পরিশোধিত।</td>
              </tr>
            <?php endif; ?>
          </tbody>
          <?php if (!empty($due_sales)): ?>
            <tfoot class="fw-bold border-top-2">
              <tr>
                <td colspan="5" class="text-end">Total Pending Baki:</td>
                <td class="text-end text-danger fs-5"><?= number_format($total_due_sum, 0); ?></td>
                <td></td>
              </tr>
            </tfoot>
          <?php endif; ?>
        </table>
      </div>
    </div>
  </div>

  <!-- Due Collection History -->
  <div class="card border-0 shadow-sm mb-4">
    <div class="card-header fw-semibold">
      <i class="bi bi-clock-history"></i> Recent Baki Collection History
    </div>
    <div class="card-body p-0">
      <div class="table-responsive">
        <table class="table table-sm table-hover align-middle mb-0">
          <thead>
            <tr>
              <th>Date & Time</th>
              <th>Customer Name</th>
              <th>Invoice No</th>
              <th>Note</th>
              <th class="text-end">Collected Amount</th>
            </tr>
          </thead>
          <tbody>
            <?php if (!empty($payment_history)): ?>
              <?php foreach ($payment_history as $ph): ?>
                <tr>
                  <td class="small text-muted"><?= date('d M Y, h:i A', strtotime($ph['created_at'])); ?></td>
                  <td class="fw-semibold">
                    <?= htmlspecialchars($ph['customer_name']); ?>
                    <?php if (!empty($ph['customer_phone'])): ?>
                      <small class="text-muted">(<?= htmlspecialchars($ph['customer_phone']); ?>)</small>
                    <?php endif; ?>
                  </td>
                  <td class="text-primary small fw-semibold"><?= htmlspecialchars($ph['invoice_no']); ?></td>
                  <td class="small"><?= htmlspecialchars($ph['note'] ?: '-'); ?></td>
                  <td class="text-end fw-bold text-success">+ <?= number_format((int)round((float)$ph['paid_amount']), 0); ?></td>
                </tr>
              <?php endforeach; ?>
            <?php else: ?>
              <tr>
                <td colspan="5" class="text-center text-muted py-3">No due collection history yet.</td>
              </tr>
            <?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>
  </div>
</div>

<!-- Collect Due Modal -->
<div class="modal fade" id="collectDueModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog">
    <div class="modal-content">
      <form method="POST" action="due_management.php">
        <input type="hidden" name="action" value="collect_due">
        <input type="hidden" name="sale_id" id="modalSaleId" value="">

        <div class="modal-header bg-success text-white">
          <h5 class="modal-title"><i class="bi bi-cash-coin"></i> Collect Baki (Due)</h5>
          <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
        </div>
        <div class="modal-body">
          <div class="mb-2">
            <span class="text-muted small">Customer:</span>
            <strong id="modalDueCustomer"></strong>
          </div>
          <div class="mb-3">
            <span class="text-muted small">Invoice:</span>
            <strong class="text-primary" id="modalDueInvoice"></strong>
            <span class="ms-3 text-muted small">Remaining Due:</span>
            <strong class="text-danger fs-5" id="modalRemainingDue">0</strong>
          </div>

          <div class="mb-3">
            <label class="form-label fw-semibold">Collect Amount <span class="text-danger">*</span></label>
            <input type="number" step="1" min="1" name="collect_amount" id="modalCollectInput" class="form-control form-control-lg fw-bold text-success" required>
          </div>

          <div class="mb-2">
            <label class="form-label">Note (Optional)</label>
            <input type="text" name="payment_note" class="form-control" placeholder="e.g. Cash / bKash / Partial payment">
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
function openCollectModal(saleId, customerName, invoiceNo, dueAmount) {
  document.getElementById('modalSaleId').value = saleId;
  document.getElementById('modalDueCustomer').textContent = customerName;
  document.getElementById('modalDueInvoice').textContent = invoiceNo;
  document.getElementById('modalRemainingDue').textContent = dueAmount;

  const inp = document.getElementById('modalCollectInput');
  inp.max = dueAmount;
  inp.value = dueAmount;

  const modal = new bootstrap.Modal(document.getElementById('collectDueModal'));
  modal.show();
}

function filterDueRows() {
  const q = document.getElementById('dueSearchInput').value.trim().toLowerCase();
  const rows = document.querySelectorAll('.due-row');
  const emptyRow = document.getElementById('dueEmptyRow');
  let visible = 0;

  rows.forEach(row => {
    const match = (row.dataset.search || '').includes(q);
    row.style.display = match ? '' : 'none';
    if (match) visible++;
  });

  if (emptyRow) {
    emptyRow.classList.toggle('d-none', visible > 0 || rows.length === 0);
  }
}
</script>

<?php include_once 'includes/footer.php'; ?>