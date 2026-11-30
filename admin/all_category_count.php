<?php
require_once 'auth/config.php';
require_admin();

$page_title = "All Category Summary";
$current_page = "category";

// Fetch all categories along with item count, total stock, and total purchase price (purchase_price * stock)
$sql = "
    SELECT 
        c.id,
        c.name,
        c.category_photo,
        COUNT(p.id) AS category_item,
        COALESCE(SUM(p.stock), 0) AS total_stock,
        COALESCE(SUM(COALESCE(p.purchase_price, 0) * COALESCE(p.stock, 0)), 0.00) AS total_price
    FROM categories c
    LEFT JOIN products p 
        ON LOWER(p.category_name) = LOWER(c.name) 
        AND p.deleted_at IS NULL
    GROUP BY c.id, c.name, c.category_photo
    ORDER BY c.id ASC
";

$stmt = $pdo->query($sql);
$category_summaries = $stmt->fetchAll(PDO::FETCH_ASSOC);

$grand_category_total = count($category_summaries);
$grand_item_total = 0;
$grand_stock_total = 0;
$grand_price_total = 0.00;

foreach ($category_summaries as $row) {
    $grand_item_total += (int)($row['category_item'] ?? 0);
    $grand_stock_total += (int)($row['total_stock'] ?? 0);
    $grand_price_total += (float)($row['total_price'] ?? 0);
}

include_once 'includes/header.php';
?>

<div class="my-4 px-2 flex-shrink-0">
  <div class="d-flex justify-content-between align-items-center gap-3 flex-wrap">
    <input
      type="search"
      id="summarySearchInput"
      class="form-control"
      style="width: min(18rem, 100%);"
      placeholder="Search category..."
      aria-label="Search category"
      oninput="searchSummaryTable()"
    >
    <span class="badge bg-success fs-6">
      Total Categories: <?= number_format($grand_category_total); ?>
    </span>
    <a href="category_details.php" class="btn btn-outline-secondary">Back</a>
  </div>
</div>

<div class="card border-0 shadow-sm flex-grow-1 overflow-hidden">
  <div class="card-body p-0 h-100">
    <div class="table-responsive h-100 overflow-y-auto">
      <table class="table table-hover align-middle mb-0">
        <thead class="table-success position-sticky top-0 z-2">
          <tr>
            <th class="bg-success text-white">Category Image</th>
            <th class="bg-success text-white">Category Item</th>
            <th class="bg-success text-white text-center">Total Stock</th>
            <th class="bg-success text-white text-end">Total Price</th>
          </tr>
        </thead>
        <tbody>
          <?php if (!empty($category_summaries)): ?>
            <?php foreach ($category_summaries as $cat): ?>
              <?php
                $cat_name = $cat['name'] ?? '';
                $cat_photo = !empty($cat['category_photo']) ? htmlspecialchars($cat['category_photo']) : 'default-avatar.svg';
                $item_count = (int)($cat['category_item'] ?? 0);
                $cat_stock = (int)($cat['total_stock'] ?? 0);
                $cat_price = (float)($cat['total_price'] ?? 0);
                $details_url = 'category_details.php?category=' . urlencode(strtolower(trim($cat_name)));
              ?>
              <tr class="summary-row" data-search="<?= htmlspecialchars(strtolower($cat_name), ENT_QUOTES); ?>">
                <td>
                  <div class="d-flex align-items-center gap-2">
                    <a href="<?= $details_url; ?>">
                      <img
                        src="../uploads/categories/<?= $cat_photo; ?>"
                        alt="<?= htmlspecialchars($cat_name); ?>"
                        style="width: 42px; height: 42px; object-fit: cover; border-radius: 4px;"
                        onerror="this.src='../uploads/categories/default-avatar.svg';"
                      >
                    </a>
                    <a href="<?= $details_url; ?>" class="fw-semibold text-decoration-none text-dark">
                      <?= htmlspecialchars($cat_name); ?>
                    </a>
                  </div>
                </td>
                <td>
                  <a href="<?= $details_url; ?>" class="text-decoration-none">
                    <span class="badge bg-light text-dark border fs-6"><?= number_format($item_count); ?></span>
                  </a>
                </td>
                <td class="text-center fw-semibold text-primary">
                  <?= number_format($cat_stock); ?>
                </td>
                <td class="text-end fw-bold text-success">
                  <?= number_format($cat_price, 2); ?>
                </td>
              </tr>
            <?php endforeach; ?>
            <tr id="summarySearchEmpty" class="d-none">
              <td colspan="4" class="text-center text-muted py-4">No matching categories found.</td>
            </tr>
          <?php else: ?>
            <tr>
              <td colspan="4" class="text-center text-muted py-4">No category data found.</td>
            </tr>
          <?php endif; ?>
        </tbody>
        <tfoot class="table-light fw-bold border-top-2">
          <tr>
            <td>
              Total Categories: <span class="text-dark"><?= number_format($grand_category_total); ?></span>
            </td>
            <td>
              Total Items: <span class="text-dark"><?= number_format($grand_item_total); ?></span>
            </td>
            <td class="text-center text-primary">
              Total Stock: <?= number_format($grand_stock_total); ?>
            </td>
            <td class="text-end text-success">
              Total Price: <?= number_format($grand_price_total, 2); ?>
            </td>
          </tr>
        </tfoot>
      </table>
    </div>
  </div>
</div>

<script>
function searchSummaryTable() {
  const query = document.getElementById('summarySearchInput').value.trim().toLocaleLowerCase();
  const rows = document.querySelectorAll('tr.summary-row');
  const emptyRow = document.getElementById('summarySearchEmpty');
  let visible = 0;

  rows.forEach(row => {
    const text = (row.dataset.search || '').toLocaleLowerCase();
    const match = text.includes(query);
    row.style.display = match ? '' : 'none';
    if (match) visible++;
  });

  if (emptyRow) {
    emptyRow.classList.toggle('d-none', visible > 0 || rows.length === 0);
  }
}
</script>

<?php include_once 'includes/footer.php'; ?>