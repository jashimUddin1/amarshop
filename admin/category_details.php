<?php
require_once 'auth/config.php';
require_admin();

$category_param = trim($_GET['category'] ?? '');

if ($category_param === '') {
    $_SESSION['error'] = "Please select a category to view details.";
    header("Location: categories.php");
    exit;
}

// Fetch matching category info (case-insensitive)
$cat_stmt = $pdo->prepare("SELECT * FROM categories WHERE LOWER(name) = LOWER(:cat_name) LIMIT 1");
$cat_stmt->execute(['cat_name' => $category_param]);
$category_row = $cat_stmt->fetch(PDO::FETCH_ASSOC);

$display_category_name = $category_row['name'] ?? ucfirst($category_param);
$page_title = $display_category_name . " - Category Details";
$current_page = "category";

// Fetch products under this category (excluding soft-deleted if deleted_at is used)
$prod_stmt = $pdo->prepare("
    SELECT * FROM products 
    WHERE LOWER(category_name) = LOWER(:cat_name) 
      AND deleted_at IS NULL 
    ORDER BY id DESC
");
$prod_stmt->execute(['cat_name' => $category_param]);
$products = $prod_stmt->fetchAll(PDO::FETCH_ASSOC);

$total_stock = 0;
$total_purchase_unit = 0.00;
$total_price_sum = 0.00;

foreach ($products as $p) {
    $stock = (int)($p['stock'] ?? 0);
    $purchase = (float)($p['purchase_price'] ?? 0);
    $row_total_price = $purchase * $stock;

    $total_stock += $stock;
    $total_purchase_unit += $purchase;
    $total_price_sum += $row_total_price;
}

include_once 'includes/header.php';
?>

<div class="my-4 px-2 flex-shrink-0">
  <div class="d-flex justify-content-between align-items-center gap-3 flex-wrap">
    <input
      type="search"
      id="productSearchInput"
      class="form-control"
      style="width: min(18rem, 100%);"
      placeholder="Search by code or name..."
      aria-label="Search products"
      oninput="searchProductTable()"
    >
    <span class="badge bg-secondary fs-6">
      Total Items: <?= count($products); ?>
    </span>
     <a href="categories.php" class="btn btn-outline-secondary">
       Back
    </a>
  </div>
</div>

<div class="card border-0 shadow-sm flex-grow-1 overflow-hidden">
  <div class="card-body p-0 h-100">
    <div class="table-responsive h-100 overflow-y-auto">
      <table class="table table-hover align-middle mb-0">
        <thead class="table-success position-sticky top-0 z-2">
          <tr>
            <th class="bg-success text-white">Image</th>
            <th class="bg-success text-white">Code</th>
            <th class="bg-success text-white">Name</th>
            <th class="bg-success text-white text-end">Purchase</th>
            <th class="bg-success text-white text-center">Stock</th>
            <th class="bg-success text-white text-end">Total Price</th>
            <th class="bg-success text-white text-end">Actions</th>
          </tr>
        </thead>
        <tbody>
          <?php if (!empty($products)): ?>
            <?php foreach ($products as $prod): ?>
              <?php
                $img_file = !empty($prod['main_img']) ? htmlspecialchars($prod['main_img']) : 'default-avatar.svg';
                $stock_qty = (int)($prod['stock'] ?? 0);
                $purchase_price = (float)($prod['purchase_price'] ?? 0);
                $row_total = $purchase_price * $stock_qty;

                $search_blob = implode(' ', [
                    $prod['product_code'] ?? '',
                    $prod['name'] ?? ''
                ]);
              ?>
              <tr class="product-row" data-search="<?= htmlspecialchars($search_blob, ENT_QUOTES); ?>">
                <td>
                  <img
                    src="../uploads/<?= $img_file; ?>"
                    alt="<?= htmlspecialchars($prod['name']); ?>"
                    style="width: 45px; height: 45px; object-fit: cover; border-radius: 4px;"
                    onerror="this.src='../uploads/categories/default-avatar.svg';"
                  >
                </td>
                <td class="fw-semibold"><?= htmlspecialchars($prod['product_code']); ?></td>
                <td><?= htmlspecialchars($prod['name']); ?></td>
                <td class="text-end"><?= number_format($purchase_price, 2); ?></td>
                <td class="text-center"><?= $stock_qty; ?></td>
                <td class="text-end fw-semibold"><?= number_format($row_total, 2); ?></td>
                <td class="text-end">
                  <a href="product_edit.php?id=<?= (int)$prod['id']; ?>" class="btn btn-sm btn-outline-warning" title="Edit Product">
                    <i class="bi bi-pencil-square"></i> Edit
                  </a>
                </td>
              </tr>
            <?php endforeach; ?>
            <tr id="productSearchEmpty" class="d-none">
              <td colspan="7" class="text-center text-muted py-4">No matching products found.</td>
            </tr>
          <?php else: ?>
            <tr>
              <td colspan="7" class="text-center text-muted py-4">
                No products found in "<?= htmlspecialchars($display_category_name); ?>".
              </td>
            </tr>
          <?php endif; ?>
        </tbody>
        <tfoot class="table-light fw-bold border-top-2">
          <tr>
            <td colspan="4" class="text-end">Total:</td>
            
            <td class="text-center text-primary"><?= number_format($total_stock); ?></td>
            <td class="text-end text-success" title="Total Purchase Value (Purchase × Stock)">
              <?= number_format($total_price_sum, 2); ?>
            </td>
            <td class="text-end">
              <a href="all_category_count.php" class="btn btn-sm btn-outline-success">All Categories</a>
            </td>
          </tr>
        </tfoot>
      </table>
    </div>
  </div>
</div>

<script>
function searchProductTable() {
  const query = document.getElementById('productSearchInput').value.trim().toLocaleLowerCase();
  const rows = document.querySelectorAll('tr.product-row');
  const emptyRow = document.getElementById('productSearchEmpty');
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