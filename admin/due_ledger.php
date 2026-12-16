<?php
require_once 'auth/config.php';
require_once __DIR__ . '/../core/sales_admin.php';
require_admin();
ensure_sales_return_tables($pdo);

$customer_phone = is_string($_GET['phone'] ?? null) ? trim($_GET['phone']) : '';
$customer_name = is_string($_GET['name'] ?? null) ? trim($_GET['name']) : '';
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
      <div class="card-header fw-semibold"><i class="bi bi-receipt"></i> Customer Invoices</div>
      <div class="table-responsive">
        <table class="table table-sm table-hover align-middle mb-0">
          <thead><tr><th>Invoice</th><th>Date</th><th class="text-end">Due</th><th class="text-end">Actions</th></tr></thead>
          <tbody>
            <?php foreach (array_reverse($customer_sales) as $sale): ?>
              <?php
                $return_url = 'sale_returns.php?sale_id=' . (int)$sale['id'];
                $return_url .= $display_phone !== ''
                    ? '&ledger_phone=' . rawurlencode($display_phone)
                    : '&ledger_name=' . rawurlencode($display_name);
              ?>
              <tr>
                <td class="fw-semibold text-primary"><?= htmlspecialchars((string)$sale['invoice_no'], ENT_QUOTES, 'UTF-8'); ?></td>
                <td class="small text-muted"><?= date('d M Y, h:i A', strtotime((string)$sale['created_at'])); ?></td>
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
                  <a class="btn btn-sm btn-outline-danger" href="<?= htmlspecialchars($return_url, ENT_QUOTES, 'UTF-8'); ?>">
                    <i class="bi bi-arrow-counterclockwise"></i> Product Return
                  </a>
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
          <?php $running_balance = 0.0; ?>
          <?php foreach ($events as $event): ?>
            <?php $running_balance += $event['debit'] - $event['credit']; ?>
            <tr>
              <td class="text-nowrap small"><?= date('d/m/Y', strtotime($event['date'])); ?><br><span class="text-muted"><?= date('h:i A', strtotime($event['date'])); ?></span></td>
              <td><?= htmlspecialchars($event['description'], ENT_QUOTES, 'UTF-8'); ?></td>
              <td class="text-end"><?= $event['debit'] > 0 ? number_format($event['debit'], 0) : '—'; ?></td>
              <td class="text-end text-success"><?= $event['credit'] > 0 ? number_format($event['credit'], 0) : '—'; ?></td>
              <td class="text-end fw-semibold <?= $running_balance > 0 ? 'text-danger' : 'text-success'; ?>"><?= number_format($running_balance, 0); ?></td>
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
