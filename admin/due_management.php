<?php
require_once 'auth/config.php';
require_once __DIR__ . '/../core/sales_admin.php';
require_admin();
ensure_sales_return_tables($pdo);

$page_title = "Baki (Due) Management";
$current_page = "baki_list";

// Handle Due Collection Payment
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'collect_due') {
    $return_phone = is_string($_POST['return_customer_phone'] ?? null) ? trim($_POST['return_customer_phone']) : '';
    $return_name = is_string($_POST['return_customer_name'] ?? null) ? trim($_POST['return_customer_name']) : '';
    $redirect_to = $return_phone !== ''
        ? 'due_ledger.php?phone=' . rawurlencode($return_phone)
        : ($return_name !== '' ? 'due_ledger.php?name=' . rawurlencode($return_name) : 'due_management.php');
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
        header('Location: ' . $redirect_to);
        exit;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $_SESSION['error'] = $e->getMessage();
        header('Location: ' . $redirect_to);
        exit;
    }
}

// Group outstanding invoices by customer and include payment activity in the sort order.
$due_stmt = $pdo->query("
    SELECT
        s.id,
        s.customer_name,
        s.customer_phone,
        s.due_amount,
        GREATEST(
            s.created_at,
            COALESCE(dp.last_payment_at, s.created_at),
            COALESCE(sr.last_return_at, s.created_at)
        ) AS last_updated
    FROM sales s
    LEFT JOIN (
        SELECT sale_id, MAX(created_at) AS last_payment_at
        FROM due_payments
        GROUP BY sale_id
    ) dp ON dp.sale_id = s.id
    LEFT JOIN (
        SELECT sale_id, MAX(created_at) AS last_return_at
        FROM sales_returns
        GROUP BY sale_id
    ) sr ON sr.sale_id = s.id
    ORDER BY last_updated DESC, s.id DESC
");
$all_sales = $due_stmt->fetchAll(PDO::FETCH_ASSOC);
$due_customers = [];
foreach ($all_sales as $sale) {
    $customer_phone = trim((string)($sale['customer_phone'] ?? ''));
    $customer_name = trim((string)($sale['customer_name'] ?? ''));
    $customer_key = $customer_phone !== ''
        ? 'phone:' . strtolower($customer_phone)
        : 'name:' . strtolower($customer_name);

    if (!isset($due_customers[$customer_key])) {
        $due_customers[$customer_key] = [
            'customer_name' => $customer_name !== '' ? $customer_name : 'Walk-in Customer',
            'customer_phone' => $customer_phone,
            'due_amount' => 0.0,
            'pending_invoices' => 0,
            'last_updated' => (string)$sale['last_updated'],
        ];
    }
    if (strtotime((string)$sale['last_updated']) > strtotime($due_customers[$customer_key]['last_updated'])) {
        $due_customers[$customer_key]['last_updated'] = (string)$sale['last_updated'];
    }
    if ((float)$sale['due_amount'] > 0) {
        $due_customers[$customer_key]['due_amount'] += (float)$sale['due_amount'];
        $due_customers[$customer_key]['pending_invoices']++;
    }
}
$due_customers = array_values(array_filter(
    $due_customers,
    static fn(array $customer): bool => $customer['due_amount'] > 0
));
usort($due_customers, static function (array $left, array $right): int {
    return strcmp($right['last_updated'], $left['last_updated']);
});

// Fetch recent due collection history
$history_stmt = $pdo->query("
    SELECT dp.*, s.invoice_no
    FROM due_payments dp
    JOIN sales s ON s.id = dp.sale_id
    ORDER BY dp.id DESC
    LIMIT 50
");
$payment_history = $history_stmt->fetchAll(PDO::FETCH_ASSOC);

$total_due_sum = 0.0;
$due_invoice_count = 0;
foreach ($due_customers as $customer) {
    $total_due_sum += $customer['due_amount'];
    $due_invoice_count += $customer['pending_invoices'];
}
$due_customer_count = count($due_customers);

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
            <div class="fs-4 fw-bold text-warning"><?= $due_invoice_count; ?></div>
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
        placeholder="Search customer or phone..."
        oninput="filterDueRows()"
      >
    </div>
    <div class="card-body p-0">
      <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
          <thead>
            <tr>
              <th>Customer Name</th>
              <th class="text-center">Pending Invoices</th>
              <th>Last Updated</th>
              <th class="text-end">Total Baki (Due)</th>
              <th class="text-end">Action</th>
            </tr>
          </thead>
          <tbody>
            <?php if (!empty($due_customers)): ?>
              <?php foreach ($due_customers as $customer): ?>
                <?php
                  $customer_name = (string)$customer['customer_name'];
                  $customer_phone = (string)$customer['customer_phone'];
                  $due_amount = (float)$customer['due_amount'];
                  $search_blob = strtolower($customer_name . ' ' . $customer_phone);
                  $ledger_url = 'due_ledger.php?' . ($customer_phone !== ''
                      ? 'phone=' . rawurlencode($customer_phone)
                      : 'name=' . rawurlencode($customer_name));
                ?>
                <tr class="due-row" data-search="<?= htmlspecialchars($search_blob, ENT_QUOTES); ?>">
                  <td>
                    <div class="fw-bold"><?= htmlspecialchars($customer_name, ENT_QUOTES, 'UTF-8'); ?></div>
                    <?php if ($customer_phone !== ''): ?>
                      <small class="text-muted"><i class="bi bi-telephone"></i> <?= htmlspecialchars($customer_phone, ENT_QUOTES, 'UTF-8'); ?></small>
                    <?php endif; ?>
                  </td>
                  <td class="text-center"><?= (int)$customer['pending_invoices']; ?></td>
                  <td class="small text-muted"><?= date('d M Y, h:i A', strtotime((string)$customer['last_updated'])); ?></td>
                  <td class="text-end fw-bold text-danger fs-6"><?= number_format($due_amount, 0); ?></td>
                  <td class="text-end">
                    <a class="btn btn-sm btn-outline-primary" href="<?= htmlspecialchars($ledger_url, ENT_QUOTES, 'UTF-8'); ?>">
                      <i class="bi bi-journal-text"></i> View Khata
                    </a>
                  </td>
                </tr>
              <?php endforeach; ?>
              <tr id="dueEmptyRow" class="d-none">
                <td colspan="5" class="text-center text-muted py-4">No matching due records found.</td>
              </tr>
            <?php else: ?>
              <tr>
                <td colspan="5" class="text-center text-muted py-4">কোনো বাকি নেই! সব কাস্টমারের হিসাব পরিশোধিত।</td>
              </tr>
            <?php endif; ?>
          </tbody>
          <?php if (!empty($due_customers)): ?>
            <tfoot class="fw-bold border-top-2">
              <tr>
                <td colspan="3" class="text-end">Total Pending Baki:</td>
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
                  <td class="small fw-semibold">
                    <a class="text-primary text-decoration-none" href="sales_invoices.php?invoice_no=<?= rawurlencode((string)$ph['invoice_no']); ?>">
                      <?= htmlspecialchars((string)$ph['invoice_no'], ENT_QUOTES, 'UTF-8'); ?>
                    </a>
                  </td>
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

<script>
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