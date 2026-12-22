<?php
require_once __DIR__ . '/auth/config.php';
require_once __DIR__ . '/../core/cash_flow.php';
require_once __DIR__ . '/../core/purchase_admin.php';
require_once __DIR__ . '/../core/sales_admin.php';
require_admin();
ensure_cash_flow_tables($pdo);
ensure_purchase_tables($pdo);
ensure_sales_return_tables($pdo);

$csrf_token = $_SESSION['cash_flow_csrf'] ?? bin2hex(random_bytes(32));
$_SESSION['cash_flow_csrf'] = $csrf_token;
$notice = is_array($_SESSION['cash_flow_notice'] ?? null) ? $_SESSION['cash_flow_notice'] : null;
unset($_SESSION['cash_flow_notice']);

$today = new DateTimeImmutable('today');
$today_value = $today->format('Y-m-d');
$current_month = $today->format('Y-m');
$current_year = $today->format('Y');
$period = is_string($_GET['period'] ?? null) ? $_GET['period'] : 'month';
$date_from = is_string($_GET['date_from'] ?? null) ? $_GET['date_from'] : $today_value;
$date_to = is_string($_GET['date_to'] ?? null) ? $_GET['date_to'] : $today_value;
$selected_month = is_string($_GET['month'] ?? null) ? $_GET['month'] : $current_month;
$selected_year = is_string($_GET['year'] ?? null) ? $_GET['year'] : $current_year;
$filter_error = '';
$period_start = null;
$period_end = null;
$period_label = 'Lifetime';
$parse_date = static function (string $value, string $format): ?DateTimeImmutable {
    $date = DateTimeImmutable::createFromFormat('!' . $format, $value);
    $errors = DateTimeImmutable::getLastErrors();
    $has_errors = $errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0);
    if (!$date || $has_errors || $date->format($format) !== $value) {
        return null;
    }

    return $date;
};

if (!in_array($period, ['today', 'custom', 'month', 'year', 'lifetime'], true)) {
    $period = 'month';
    $filter_error = 'Choose a valid cash-flow period.';
}

switch ($period) {
    case 'today':
        $period_start = $today;
        $period_end = $today->modify('+1 day');
        $period_label = 'Today - ' . $today->format('d M Y');
        break;

    case 'custom':
        $start_date = $parse_date($date_from, 'Y-m-d');
        $end_date = $parse_date($date_to, 'Y-m-d');
        if (!$start_date || !$end_date || $start_date > $end_date || $end_date > $today) {
            $period = 'today';
            $period_start = $today;
            $period_end = $today->modify('+1 day');
            $period_label = 'Today - ' . $today->format('d M Y');
            $filter_error = 'Enter a valid date range ending today or earlier.';
            $date_from = $today_value;
            $date_to = $today_value;
            break;
        }

        $period_start = $start_date;
        $period_end = $end_date->modify('+1 day');
        $period_label = $start_date->format('d M Y') . ' - ' . $end_date->format('d M Y');
        break;

    case 'month':
        $month_date = $parse_date($selected_month, 'Y-m');
        $current_month_date = $today->modify('first day of this month');
        if (!$month_date || $month_date > $current_month_date) {
            $period = 'month';
            $selected_month = $current_month;
            $month_date = $current_month_date;
            $filter_error = 'Choose a valid month up to the current month.';
        }

        $period_start = $month_date->modify('first day of this month');
        $period_end = $period_start->modify('first day of next month');
        $period_label = $period_start->format('F Y');
        break;

    case 'year':
        if (!preg_match('/^\d{4}$/D', $selected_year) || (int)$selected_year < 1000 || (int)$selected_year > (int)$current_year) {
            $period = 'year';
            $selected_year = $current_year;
            $filter_error = 'Choose a valid year up to the current year.';
        }

        $period_start = new DateTimeImmutable($selected_year . '-01-01');
        $period_end = $period_start->modify('+1 year');
        $period_label = $selected_year;
        break;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $submitted_token = is_string($_POST['csrf_token'] ?? null) ? $_POST['csrf_token'] : '';
        if (!hash_equals($csrf_token, $submitted_token)) {
            throw new InvalidArgumentException('Request verification failed. Reload the page and try again.');
        }

        $entry_type = is_string($_POST['entry_type'] ?? null) ? $_POST['entry_type'] : '';
        $entry_date = is_string($_POST['entry_date'] ?? null) ? $_POST['entry_date'] : '';
        $entry_time = is_string($_POST['entry_time'] ?? null) ? $_POST['entry_time'] : '';
        $title = trim((string)($_POST['title'] ?? ''));
        $amount = filter_var($_POST['amount'] ?? null, FILTER_VALIDATE_FLOAT);
        $note = trim((string)($_POST['note'] ?? ''));

        $valid_date = DateTime::createFromFormat('!Y-m-d', $entry_date);
        $valid_time = preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $entry_time) === 1;
        $today = new DateTime('today');

        if (
            !in_array($entry_type, ['in', 'out'], true) ||
            !$valid_date || $valid_date->format('Y-m-d') !== $entry_date || $valid_date > $today ||
            !$valid_time ||
            $title === '' || strlen($title) > 180 ||
            $amount === false || $amount <= 0 || $amount > 9999999999.99 ||
            strlen($note) > 500
        ) {
            throw new InvalidArgumentException('Enter a valid type, title, amount, date, time and optional note.');
        }

        $insert = $pdo->prepare("
                                INSERT INTO cash_flow_entries
                                    (entry_type, entry_date, entry_time, title, amount, note, created_by_admin_id)
                                VALUES (:type, :date, :time, :title, :amount, :note, :admin_id)
                            ");
        $insert->execute([
            ':type' => $entry_type,
            ':date' => $entry_date,
            ':time' => $entry_time . ':00',
            ':title' => $title,
            ':amount' => round((float)$amount, 2),
            ':note' => $note !== '' ? $note : null,
            ':admin_id' => (int)($_SESSION['admin_user_id'] ?? $_SESSION['user_id'] ?? 0) ?: null,
        ]);
        $_SESSION['cash_flow_notice'] = ['type' => 'success', 'message' => 'Cash flow entry recorded.'];
    } catch (InvalidArgumentException $e) {
        $_SESSION['cash_flow_notice'] = ['type' => 'warning', 'message' => $e->getMessage()];
    } catch (Throwable $e) {
        error_log('Cash flow entry failed: ' . $e->getMessage());
        $_SESSION['cash_flow_notice'] = ['type' => 'danger', 'message' => 'Cash flow entry could not be saved. Please try again.'];
    }

    header('Location: cash_flow.php');
    exit;
}

$events = $pdo->query("
    SELECT event_date, event_title, event_note, event_type, amount
    FROM (
        SELECT
            s.created_at AS event_date,
            CONCAT('Cash sale - Invoice ', s.invoice_no) AS event_title,
            s.customer_name AS event_note,
            'in' AS event_type,
            GREATEST(
                0,
                s.paid_amount - COALESCE(dp.collected_amount, 0) + COALESCE(sr.refunded_amount, 0)
            ) AS amount
        FROM sales s
        LEFT JOIN (
            SELECT sale_id, SUM(paid_amount) AS collected_amount
            FROM due_payments GROUP BY sale_id
        ) dp ON dp.sale_id = s.id
        LEFT JOIN (
            SELECT sale_id, SUM(refunded_amount) AS refunded_amount
            FROM sales_returns GROUP BY sale_id
        ) sr ON sr.sale_id = s.id
        WHERE s.paid_amount > 0 OR COALESCE(dp.collected_amount, 0) > 0

        UNION ALL

        SELECT
            dp.created_at AS event_date,
            CONCAT('Baki collected - Invoice ', s.invoice_no) AS event_title,
            COALESCE(dp.note, dp.customer_name) AS event_note,
            'in' AS event_type,
            dp.paid_amount AS amount
        FROM due_payments dp
        JOIN sales s ON s.id = dp.sale_id

        UNION ALL

        SELECT
            sr.created_at AS event_date,
            CONCAT('Sales return refund - ', sr.return_code) AS event_title,
            sr.reason AS event_note,
            'out' AS event_type,
            sr.refunded_amount AS amount
        FROM sales_returns sr
        WHERE sr.refunded_amount > 0

        UNION ALL

        SELECT
            pp.paid_at AS event_date,
            CONCAT('Purchase payment - ', p.purchase_code) AS event_title,
            COALESCE(pp.note, s.name) AS event_note,
            'out' AS event_type,
            pp.amount AS amount
        FROM purchase_payments pp
        JOIN purchases p ON p.id = pp.purchase_id
        JOIN suppliers s ON s.id = p.supplier_id
        WHERE pp.payment_method = 'cash'

        UNION ALL

       SELECT
            CONCAT(cfe.entry_date, ' ', COALESCE(cfe.entry_time, '00:00:00')) AS event_date,
            cfe.title AS event_title,
            cfe.note AS event_note,
            cfe.entry_type AS event_type,
            cfe.amount AS amount
        FROM cash_flow_entries cfe
    ) cash_events
    WHERE amount > 0
    ORDER BY event_date ASC, event_title ASC
")->fetchAll(PDO::FETCH_ASSOC);

$cash_in_total = 0.0;
$cash_out_total = 0.0;
$running_balance = 0.0;
$filtered_events = [];
foreach ($events as &$event) {
    $event['amount'] = (float)$event['amount'];
    $event_date = substr((string)$event['event_date'], 0, 10);
    if ($period_end && $event_date >= $period_end->format('Y-m-d')) {
        break;
    }

    if ($event['event_type'] === 'in') {
        $running_balance += $event['amount'];
    } else {
        $running_balance -= $event['amount'];
    }
    $event['balance'] = $running_balance;

    if ($period_start && $event_date < $period_start->format('Y-m-d')) {
        continue;
    }

    if ($event['event_type'] === 'in') {
        $cash_in_total += $event['amount'];
    } else {
        $cash_out_total += $event['amount'];
    }
    $filtered_events[] = $event;
}
unset($event);
$cash_balance = $running_balance;
$events = array_reverse($filtered_events);

$page_title = 'Cash Flow';
$current_page = 'sales';
include_once __DIR__ . '/includes/header.php';
?>

<style>
    .cash-flow-page-scroll-container {
        flex: 1 1 auto;
        min-height: 0;
        overflow-x: hidden;
        overflow-y: auto;
    }
</style>

<div class="cash-flow-page-scroll-container container-fluid px-2 py-3">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-0">
        <div>
            <a href="cash_memo.php" class="btn btn-sm btn-outline-secondary mb-2"><i class="bi bi-arrow-left"></i> Cash Memo</a>
        </div>
        <button type="button" class="btn btn-success" data-bs-toggle="modal" data-bs-target="#cashEntryModal">
            <i class="bi bi-plus-circle"></i> Add Cash Entry
        </button>
    </div>

    <?php if ($notice): ?>
        <div class="alert alert-<?= htmlspecialchars($notice['type'], ENT_QUOTES, 'UTF-8'); ?> alert-dismissible fade show" role="alert">
            <?= htmlspecialchars($notice['message'], ENT_QUOTES, 'UTF-8'); ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    <?php endif; ?>

    <?php if ($filter_error !== ''): ?>
        <div class="alert alert-warning alert-dismissible fade show" role="alert"><?= htmlspecialchars($filter_error, ENT_QUOTES, 'UTF-8'); ?><button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button></div>
    <?php endif; ?>

    <form method="get" class="card border-0 shadow-sm mb-1">
        <div class="card-body">
            <div class="row g-2 align-items-end">
                <div class="col-3">
                    <label class="form-label" for="cashFlowPeriod">View period</label>
                    <select class="form-select" id="cashFlowPeriod" name="period">
                        <option value="today" <?= $period === 'today' ? 'selected' : ''; ?>>Today</option>
                        <option value="custom" <?= $period === 'custom' ? 'selected' : ''; ?>>Date range</option>
                        <option value="month" <?= $period === 'month' ? 'selected' : ''; ?>>Full month</option>
                        <option value="year" <?= $period === 'year' ? 'selected' : ''; ?>>Full year</option>
                        <option value="lifetime" <?= $period === 'lifetime' ? 'selected' : ''; ?>>Lifetime</option>
                    </select>
                </div>
                <div class="col-3 <?= $period === 'custom' ? '' : 'd-none'; ?>" data-cash-flow-period="custom">
                    <div class="row g-2">
                        <div class="col-6">
                            <label class="form-label" for="cashFlowDateFrom">From</label>
                            <input class="form-control" id="cashFlowDateFrom" name="date_from" type="date" value="<?= htmlspecialchars($date_from, ENT_QUOTES, 'UTF-8'); ?>" max="<?= $today_value; ?>">
                        </div>
                        <div class="col-6">
                            <label class="form-label" for="cashFlowDateTo">To</label>
                            <input class="form-control" id="cashFlowDateTo" name="date_to" type="date" value="<?= htmlspecialchars($date_to, ENT_QUOTES, 'UTF-8'); ?>" max="<?= $today_value; ?>">
                        </div>
                    </div>
                </div>
                <div class="col-3 <?= $period === 'month' ? '' : 'd-none'; ?>" data-cash-flow-period="month">
                    <label class="form-label" for="cashFlowMonth">Month</label>
                    <input class="form-control" id="cashFlowMonth" name="month" type="month" value="<?= htmlspecialchars($selected_month, ENT_QUOTES, 'UTF-8'); ?>" max="<?= $current_month; ?>">
                </div>
                <div class="col-3 <?= $period === 'year' ? '' : 'd-none'; ?>" data-cash-flow-period="year">
                    <label class="form-label" for="cashFlowYear">Year</label>
                    <input class="form-control" id="cashFlowYear" name="year" type="number" min="1000" max="<?= $current_year; ?>" step="1" value="<?= htmlspecialchars($selected_year, ENT_QUOTES, 'UTF-8'); ?>">
                </div>
                <div class="col-2">
                    <button class="btn btn-primary w-100" type="submit"><i class="bi bi-funnel"></i> Apply</button>
                </div>
            </div>
        </div>
    </form>

    <script>
        (function() {
            const periodSelect = document.getElementById('cashFlowPeriod');
            if (!periodSelect) return;

            const periodFields = document.querySelectorAll('[data-cash-flow-period]');

            function updatePeriodFields() {
                periodFields.forEach(function(field) {
                    field.classList.toggle('d-none', field.dataset.cashFlowPeriod !== periodSelect.value);
                });
            }

            periodSelect.addEventListener('change', updatePeriodFields);
            updatePeriodFields();
        })();
    </script>


    <div class="card border-0 shadow-sm">
        <div class="card-header fw-semibold d-flex justify-content-between align-items-center gap-2">
            <span>Cash Transactions</span>
            <span class="badge text-bg-light"><?= htmlspecialchars($period_label, ENT_QUOTES, 'UTF-8'); ?></span>
        </div>
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="table-light">
                    <tr>
                        <th>Date</th>
                        <th>Details</th>
                        <th>Note</th>
                        <th class="text-end">Cash In</th>
                        <th class="text-end">Cash Out</th>
                        <th class="text-end">Balance</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!$events): ?>
                        <tr>
                            <td colspan="6" class="text-center text-muted py-4">No cash transactions recorded yet.</td>
                        </tr>
                        <?php else: foreach ($events as $event): ?>
                            <tr>
                                <td class="text-nowrap"><?= date('d M Y, h:i A', strtotime((string)$event['event_date'])); ?></td>
                                <td class="fw-semibold"><?= htmlspecialchars((string)$event['event_title'], ENT_QUOTES, 'UTF-8'); ?></td>
                                <td><?= htmlspecialchars((string)($event['event_note'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></td>
                                <td class="text-end text-success"><?= $event['event_type'] === 'in' ? '৳' . number_format($event['amount'], 2) : '—'; ?></td>
                                <td class="text-end text-danger"><?= $event['event_type'] === 'out' ? '৳' . number_format($event['amount'], 2) : '—'; ?></td>
                                <td class="text-end fw-semibold <?= $event['balance'] >= 0 ? '' : 'text-danger'; ?>">৳<?= number_format($event['balance'], 2); ?></td>
                            </tr>
                    <?php endforeach;
                    endif; ?>
                </tbody>
            </table>
        </div>
    </div>

</div>

<!-- <div class="d-flex gap-2">
        <div class="">
            
                    <div class="small text-muted">Cash In for Period</div>
                    <div class="fs-4 fw-bold text-success">৳<?= number_format($cash_in_total, 2); ?></div>
              
        </div>
        <div class="">
            
                    <div class="small text-muted">Cash Out for Period</div>
                    <div class="fs-4 fw-bold text-danger">৳<?= number_format($cash_out_total, 2); ?></div>
               
        </div>
        <div class="">
            
                    <div class="small text-muted">Closing Cash Balance</div>
                    <div class="fs-4 fw-bold <?= $cash_balance >= 0 ? 'text-primary' : 'text-danger'; ?>">৳<?= number_format($cash_balance, 2); ?></div>
               
        </div>
    </div> -->

<div class="modal fade" id="cashEntryModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <form method="post">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token, ENT_QUOTES, 'UTF-8'); ?>">
                <div class="modal-header">
                    <h2 class="modal-title h5">Add Cash Entry</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3"><label class="form-label" for="entryType">Entry type</label><select class="form-select" id="entryType" name="entry_type" required>
                            <option value="out">Cash out (expense/payment)</option>
                            <option value="in">Cash in (other receipt)</option>
                        </select></div>
                    <div class="mb-3"><label class="form-label" for="entryTitle">Details</label><input class="form-control" id="entryTitle" name="title" maxlength="180" required placeholder="e.g. Shop rent / transport"></div>
                    <div class="mb-3"><label class="form-label" for="entryAmount">Amount (৳)</label><input class="form-control" id="entryAmount" name="amount" type="number" min="01" max="9999999999.99" step="1" required></div>

                    <div class="mb-3 row g-2">
                        <div class="col-6">
                            <label class="form-label" for="entryDate">Date</label>
                            <input class="form-control" id="entryDate" name="entry_date" type="date" value="<?= date('Y-m-d'); ?>" max="<?= date('Y-m-d'); ?>" required>
                        </div>
                        <div class="col-6">
                            <label class="form-label" for="entryTime">Time</label>
                            <input class="form-control" id="entryTime" name="entry_time" type="time" value="<?= date('H:i'); ?>" required>
                        </div>
                    </div>

                    <div><label class="form-label" for="entryNote">Note (optional)</label><input class="form-control" id="entryNote" name="note" maxlength="500"></div>
                </div>
                <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-success">Save Entry</button></div>
            </form>
        </div>
    </div>
</div>

<?php include_once __DIR__ . '/includes/footer.php'; ?>