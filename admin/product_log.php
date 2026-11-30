<?php
require_once 'auth/config.php';
require_admin();

// Only CEO and MD can view Product History
$can_view_product_history = admin_can_manage_role_permissions(
  $_SESSION['user_role'] ?? ''
);

if (!$can_view_product_history) {
  $_SESSION['status'] = "You do not have permission to view Product Log.";
  $_SESSION['status_type'] = "danger";
  header("Location: products.php");
  exit;
}

$product_id    = isset($_GET['id']) ? (int)$_GET['id'] : 0;
$action_filter = trim($_GET['action'] ?? '');

// Fetch product info (if specific product_id is passed)
$product_info = null;
if ($product_id > 0) {
  $prod_stmt = $pdo->prepare("SELECT id, product_code, name, category_name, stock, main_img FROM products WHERE id = ?");
  $prod_stmt->execute([$product_id]);
  $product_info = $prod_stmt->fetch(PDO::FETCH_ASSOC);
}

// Build query joining admin_users.customar_name
$where  = [];
$params = [];

if ($product_id > 0) {
  $where[]  = "pl.product_id = ?";
  $params[] = $product_id;
}

$allowed_actions = ['create', 'stock add', 'sells', 'update', 'delete'];
if ($action_filter !== '' && in_array($action_filter, $allowed_actions, true)) {
  $where[]  = "pl.action = ?";
  $params[] = $action_filter;
}

$where_sql = !empty($where) ? ('WHERE ' . implode(' AND ', $where)) : '';

$sql = "SELECT pl.*, p.name AS product_name, p.product_code, au.customar_name AS admin_name
        FROM product_log pl
        LEFT JOIN products p ON p.id = pl.product_id
        LEFT JOIN admin_users au ON au.id = pl.admin_id
        {$where_sql}
        ORDER BY pl.id DESC";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$logs = $stmt->fetchAll(PDO::FETCH_ASSOC);

/**
 * Render expandable (minimized by default, click to expand) Old/New log cell.
 */
function renderExpandableLogCell(?string $val, string $uniqueId, string $variant = 'secondary'): string
{
  if ($val === null || trim($val) === '') {
    return '<span class="text-muted">—</span>';
  }

  $decoded = json_decode($val, true);
  $summaryText = '';
  $fullHtml = '';

  if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
    $count = count($decoded);
    $previewParts = [];
    $items = [];

    foreach ($decoded as $k => $v) {
      $label = ucwords(str_replace('_', ' ', (string)$k));
      $valueStr = is_array($v) ? json_encode($v, JSON_UNESCAPED_UNICODE) : (string)$v;
      if ($valueStr === '') {
        $valueStr = '(empty)';
      }
      if (count($previewParts) < 2) {
        $shortVal = mb_strlen($valueStr) > 18 ? mb_substr($valueStr, 0, 18) . '…' : $valueStr;
        $previewParts[] = htmlspecialchars($label) . ': ' . htmlspecialchars($shortVal);
      }
      $items[] = "<div class='py-1 border-bottom border-light-subtle'><strong>" . htmlspecialchars($label) . ":</strong> " . htmlspecialchars($valueStr) . "</div>";
    }

    $summaryText = implode(', ', $previewParts);
    if ($count > 2) {
      $summaryText .= " <span class='badge bg-{$variant}-subtle text-{$variant} border border-{$variant} ms-1'>+" . ($count - 2) . " more</span>";
    }
    $fullHtml = implode('', $items);
  } else {
    $plain = trim($val);
    $shortPlain = mb_strlen($plain) > 35 ? mb_substr($plain, 0, 35) . '…' : $plain;
    $summaryText = htmlspecialchars($shortPlain);
    $fullHtml = nl2br(htmlspecialchars($plain));
  }

  return <<<HTML
<div class="log-expand-wrapper" onclick="toggleLogExpand('{$uniqueId}', this)" style="cursor: pointer;" title="Click to expand/collapse">
  <div class="d-flex align-items-center justify-content-between gap-2 log-summary">
    <span class="text-truncate" style="max-width: 220px;">{$summaryText}</span>
    <i class="bi bi-chevron-down small text-muted flex-shrink-0 log-chevron"></i>
  </div>
  <div id="{$uniqueId}" class="log-full d-none mt-2 pt-2 border-top small">
    {$fullHtml}
  </div>
</div>
HTML;
}

$product_name_code = $product_info
  ? ($product_info['category_name'] . ' : ' . $product_info['product_code'])
  : '';

$page_title = $product_info
  ? "Product Log - " . $product_name_code
  : "All Product Logs";

$current_page = "products";

include_once 'includes/header.php';
?>

<style>
  .product-log-photo-box {
    width: 170px;
    height: 115px;
    border: 1px solid #dee2e6;
    border-radius: 14px;
    background-color: #fff;
    display: flex;
    align-items: center;
    justify-content: center;
    overflow: hidden;
    flex-shrink: 0;
  }

  .product-log-photo-box img {
    width: 100%;
    height: 100%;
    object-fit: cover;
  }
  #logSearchInput{
    width: 14rem;
  }
  @media (max-width: 575.98px) {
    .product-log-photo-box {
    width: 150px;
    height: 95px;
}
    #logSearchInput{
      width: 8rem;
    }
    }
</style>

<div class="p-3 flex-shrink-0">
  <div class="d-flex justify-content-between align-items-stretch gap-3 flex-wrap">
    <!-- Left: Product Photo (or No Photo) -->
    <?php if ($product_info): ?>
      <?php $mainImg = trim((string)($product_info['main_img'] ?? '')); ?>
      <div class="product-log-photo-box shadow-2xs">
        <?php if ($mainImg !== ''): ?>
          <img src="../uploads/<?= htmlspecialchars($mainImg); ?>"
               alt="<?= htmlspecialchars($product_info['name']); ?>"
               class="product-image-preview"
               style="cursor: zoom-in;">
        <?php else: ?>
          <span class="text-secondary fw-normal" style="font-size: 0.95rem;">No Photo</span>
        <?php endif; ?>
      </div>
    <?php else: ?>
      <div></div>
    <?php endif; ?>

    <!-- Right Column: Back on top, Name & Code in middle-right, All Actions + Search at bottom-right -->
    <div class="d-flex flex-column justify-content-between align-items-end gap-2 ms-auto">
      <a href="products.php" class="btn btn-outline-secondary btn-sm">
        Back
      </a>

      <div class="d-flex align-items-center gap-2 flex-wrap">
        <?php if ($product_info): ?>
          <h5 class="mb-0 fw-bold btn btn-sm btn-success"><?= htmlspecialchars($product_info['name']); ?></h5>
          <span class="btn btn-sm btn-secondary"><?= htmlspecialchars($product_info['product_code']); ?></span>
        <?php elseif ($product_id > 0): ?>
          <h5 class="mb-0 fw-bold">Product #<?= $product_id; ?></h5>
          <span class="badge bg-danger-subtle text-danger border border-danger">Deleted</span>
        <?php else: ?>
          <h5 class="mb-0 fw-bold">All Products</h5>
          <span class="badge bg-secondary">ALL</span>
        <?php endif; ?>
      </div>

      <div class="d-flex align-items-center gap-2 flex-wrap">
        <form method="GET" class="d-flex align-items-center gap-2 mb-0">
          <?php if ($product_id > 0): ?>
            <input type="hidden" name="id" value="<?= $product_id; ?>">
          <?php endif; ?>
          <select name="action" class="form-select form-select-sm" onchange="this.form.submit()">
            <option value="">All Actions</option>
            <option value="create" <?= $action_filter === 'create' ? 'selected' : ''; ?>>Create</option>
            <option value="stock add" <?= $action_filter === 'stock add' ? 'selected' : ''; ?>>Stock Add</option>
            <option value="sells" <?= $action_filter === 'sells' ? 'selected' : ''; ?>>Sells</option>
            <option value="update" <?= $action_filter === 'update' ? 'selected' : ''; ?>>Update</option>
            <option value="delete" <?= $action_filter === 'delete' ? 'selected' : ''; ?>>Delete</option>
          </select>
        </form>

        <input type="search" id="logSearchInput" class="form-control form-control-sm" placeholder="Search logs..." oninput="searchLogTable()">
      </div>
    </div>
  </div>
</div>

<div class="card border-0 shadow-sm flex-grow-1 overflow-hidden">
  <div class="card-body p-0 h-100">
    <div class="table-responsive h-100 overflow-y-auto">
      <table class="table table-hover align-middle mb-0">
        <thead class="table-success position-sticky top-0 z-2">
          <tr>
            <th class="bg-success text-white">#</th>
            <?php if ($product_id <= 0): ?>
              <th class="bg-success text-white">Product</th>
            <?php endif; ?>
            <th class="bg-success text-white">Date & Time</th>
            <th class="bg-success text-white">Action</th>
            <th class="bg-success text-white">Old <small class="fw-normal opacity-75">(Click to expand)</small></th>
            <th class="bg-success text-white">New <small class="fw-normal opacity-75">(Click to expand)</small></th>
            <th class="bg-success text-white">Action By</th>
          </tr>
        </thead>
        <tbody>
          <?php if (!empty($logs)): ?>
            <?php foreach ($logs as $index => $log): ?>
              <?php
              $logId  = (int)$log['id'];
              $action = $log['action'] ?? '';
              $badgeClass = match ($action) {
                'create'    => 'bg-success-subtle text-success border border-success',
                'stock add' => 'bg-info-subtle text-info border border-info',
                'sells'     => 'bg-primary-subtle text-primary border border-primary',
                'update'    => 'bg-warning-subtle text-warning border border-warning',
                'delete'    => 'bg-danger-subtle text-danger border border-danger',
                default     => 'bg-secondary-subtle text-secondary border border-secondary',
              };

              $adminIdRaw  = $log['admin_id'] ?? null;
              $adminName   = trim((string)($log['admin_name'] ?? ''));
              $adminDisplay = $adminName !== ''
                ? $adminName
                : ($adminIdRaw !== null ? ('Admin #' . $adminIdRaw) : 'Unknown');

              $searchStr = implode(' ', [
                $log['product_code'] ?? '',
                $log['product_name'] ?? '',
                $action,
                $log['old'] ?? '',
                $log['new'] ?? '',
                $adminDisplay,
                $adminIdRaw ?? '',
              ]);
              ?>
              <tr class="log-row" data-search="<?= htmlspecialchars($searchStr, ENT_QUOTES); ?>">
                <td><?= $index + 1; ?></td>
                <td class="small text-muted text-nowrap">
                  <?= date('d M Y, h:i A', strtotime($log['action_at'])); ?>
                </td>

                <?php if ($product_id <= 0): ?>
                  <td>
                    <?php if (!empty($log['product_name'])): ?>
                      <a href="product_log.php?id=<?= (int)$log['product_id']; ?>" class="text-decoration-none fw-semibold">
                        <?= htmlspecialchars($log['product_name']); ?>
                      </a>
                      <span class="badge bg-secondary ms-1"><?= htmlspecialchars($log['product_code']); ?></span>
                    <?php else: ?>
                      <span class="text-muted">Product #<?= (int)$log['product_id']; ?></span>
                    <?php endif; ?>
                  </td>
                <?php endif; ?>

                <td>
                  <span class="badge <?= $badgeClass; ?> text-uppercase">
                    <?= htmlspecialchars($action); ?>
                  </span>
                </td>

                <td class="small bg-danger-subtle bg-opacity-10" style="min-width: 190px; max-width: 280px;">
                  <?= renderExpandableLogCell($log['old'], 'log-old-' . $logId, 'danger'); ?>
                </td>

                <td class="small bg-success-subtle bg-opacity-10" style="min-width: 190px; max-width: 280px;">
                  <?= renderExpandableLogCell($log['new'], 'log-new-' . $logId, 'success'); ?>
                </td>

                <td class="text-nowrap">
                  <div class="fw-semibold text-body"><?= htmlspecialchars($adminDisplay); ?></div>
                  <?php if ($adminIdRaw !== null && $adminIdRaw !== ''): ?>
                    <div class="small text-muted">User ID: <?= htmlspecialchars((string)$adminIdRaw); ?></div>
                  <?php endif; ?>
                </td>
              </tr>
            <?php endforeach; ?>
            <tr id="logSearchEmpty" class="d-none">
              <td colspan="<?= $product_id <= 0 ? 7 : 6; ?>" class="text-center text-muted py-4">No matching logs found.</td>
            </tr>
          <?php else: ?>
            <tr>
              <td colspan="<?= $product_id <= 0 ? 7 : 6; ?>" class="text-center text-muted py-4">No activity logs found.</td>
            </tr>
          <?php endif; ?>
        </tbody>
      </table>
    </div>
  </div>
</div>

<?php include_once 'includes/footer.php'; ?>

<script>
  function toggleLogExpand(detailId, wrapper) {
    const detailEl = document.getElementById(detailId);
    const chevron = wrapper.querySelector('.log-chevron');
    if (!detailEl) return;

    const isHidden = detailEl.classList.contains('d-none');
    detailEl.classList.toggle('d-none', !isHidden);

    if (chevron) {
      chevron.classList.toggle('bi-chevron-down', !isHidden);
      chevron.classList.toggle('bi-chevron-up', isHidden);
    }
  }

  function searchLogTable() {
    const input = document.getElementById('logSearchInput');
    const rows = document.querySelectorAll('.log-row');
    const empty = document.getElementById('logSearchEmpty');
    const q = (input?.value || '').trim().toLocaleLowerCase();
    let visible = 0;

    rows.forEach(row => {
      const match = (row.dataset.search || '').toLocaleLowerCase().includes(q);
      row.style.display = match ? '' : 'none';
      if (match) visible++;
    });

    if (empty) {
      empty.classList.toggle('d-none', visible > 0 || rows.length === 0);
    }
  }
</script>