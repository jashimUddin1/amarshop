<?php
require_once 'auth/config.php';
require_once __DIR__ . '/../core/category_collections.php';
require_admin();
ensure_category_collection_column($pdo);
$csrf_token = csrf_token();

// Only CEO and MD can view Product History.
$can_view_product_history = admin_can_manage_role_permissions(
    $_SESSION['user_role'] ?? ''
);

$page_title = "Manage Products";
$current_page = "products";

// Fetch Categories & Default Category
$categories_stmt = $pdo->query("SELECT * FROM categories ORDER BY name ASC");
$categories = $categories_stmt->fetchAll(PDO::FETCH_ASSOC);

$default_category = '';
foreach ($categories as $cat) {
  if ((int)($cat['is_default'] ?? 0) === 1) {
    $default_category = (string)$cat['name'];
    break;
  }
}

// URL query (?category=...) overrides default; if none set, default category (or All) applies
$selected_category = isset($_GET['category'])
  ? trim((string)$_GET['category'])
  : $default_category;

if ($selected_category !== '' && strtolower($selected_category) !== 'all') {
  $products_stmt = $pdo->prepare("SELECT * FROM products WHERE LOWER(TRIM(category_name)) = LOWER(?) ORDER BY id DESC");
  $products_stmt->execute([$selected_category]);
} else {
  $selected_category = 'all';
  $products_stmt = $pdo->query("SELECT * FROM products ORDER BY id DESC");
}
$products = $products_stmt->fetchAll(PDO::FETCH_ASSOC);

// Fetch Collections Dynamically from Table
$collections_stmt = $pdo->query("SELECT title, slug FROM collections ORDER BY id ASC");
$collections = $collections_stmt->fetchAll(PDO::FETCH_ASSOC);

// Create a Key-Value Map for Easy Lookup [slug => title]
$collection_map = [];
foreach ($collections as $col) {
  $collection_map[$col['slug']] = $col['title'];
}

/**
 * Helper to calculate Actual Price from Sell Price and Discount (%).
 */
function calculateActualPrice(float $sellPrice, float $discountPercent): float
{
  $discounted = $sellPrice - ($sellPrice * ($discountPercent / 100));
  return max(0, round($discounted, 2));
}

/**
 * Helper to calculate markup percentage from Purchase Price and target amount.
 */
function calculateMarkupPercent(float $purchasePrice, float $targetAmount): float
{
  if ($purchasePrice <= 0) {
    return 0.0;
  }
  return round((($targetAmount - $purchasePrice) / $purchasePrice) * 100, 2);
}

include_once 'includes/header.php';
?>

<div class="p-3 flex-shrink-0">
  <div class="d-flex justify-content-between align-items-center gap-3 flex-wrap">
    <input type="search" id="productSearchInput" class="form-control flex-grow-1 flex-sm-grow-0" style="width: min(16rem, 100%);" placeholder="Search products..." aria-label="Search products" oninput="searchProductTable()">

    <div class="d-flex align-items-center gap-2 flex-shrink-0">
      <div class="dropdown">
        <button class="btn btn-outline-secondary" type="button" data-bs-toggle="dropdown" aria-expanded="false" aria-label="Filter by category: <?= htmlspecialchars($selected_category === 'all' ? 'All Categories' : $selected_category, ENT_QUOTES); ?>" title="Filter by category">
          <i class="bi bi-tags" aria-hidden="true"></i>
          <span class="d-none d-sm-inline ms-1">Category</span>
        </button>
        <ul class="dropdown-menu dropdown-menu-end">
          <li>
            <a class="dropdown-item <?= $selected_category === 'all' ? 'active' : ''; ?>" href="products.php?category=all">All Categories</a>
          </li>
          <?php foreach ($categories as $cat): ?>
            <?php $catName = (string)$cat['name']; ?>
            <li>
              <a class="dropdown-item <?= strcasecmp($selected_category, $catName) === 0 ? 'active' : ''; ?>" href="products.php?category=<?= rawurlencode($catName); ?>">
                <?= htmlspecialchars($catName); ?><?= (int)($cat['is_default'] ?? 0) === 1 ? ' (Default)' : ''; ?>
              </a>
            </li>
          <?php endforeach; ?>
        </ul>
      </div>

      <button class="btn btn-primary" type="button" data-bs-toggle="modal" data-bs-target="#addProductModal" aria-label="Add Product" title="Add Product">
        <i class="bi bi-plus-lg" aria-hidden="true"></i>
        <span class="d-none d-sm-inline ms-1">Add Product</span>
      </button>
    </div>
  </div>
</div>

<div id="alert-container" class="flex-shrink-0">
  <?php if (isset($_SESSION['status'])): ?>
    <div class="alert alert-<?= htmlspecialchars($_SESSION['status_type'] ?? 'info'); ?> alert-dismissible fade show auto-banish-alert" role="alert">
      <?= htmlspecialchars($_SESSION['status']); ?>
      <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
    </div>
    <?php
    unset($_SESSION['status']);
    unset($_SESSION['status_type']);
    ?>
  <?php endif; ?>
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
            <th class="bg-success text-white">Category</th>
            <th class="bg-success text-white">Purchase</th>
            <th class="bg-success text-white">Sell</th>
            <th class="bg-success text-white">Discount</th>
            <th class="bg-success text-white">Actual Price</th>
            <th class="bg-success text-white">Size</th>
            <th class="bg-success text-white">Color</th>
            <th class="bg-success text-white" title="Collection">Collec</th>
            <th class="bg-success text-white">Stock</th>
            <th class="bg-success text-white text-end">Actions</th>
          </tr>
        </thead>
        <tbody>
          <?php if (!empty($products)): ?>
            <?php foreach ($products as $row): ?>
              <?php
              $col_key = $row['collection_name'] ?? '';
              $full_name = $collection_map[$col_key] ?? ($col_key ?: 'N/A');

              $purchase_val = (float)($row['purchase_price'] ?? 0);
              $sell_val = (float)($row['sell_price'] ?? 0);
              $discount_val = (float)($row['discount_percent'] ?? 0);
              $actual_val = isset($row['actual_price']) && $row['actual_price'] !== null && (float)$row['actual_price'] > 0
                ? (float)$row['actual_price']
                : calculateActualPrice($sell_val, $discount_val);

              $reseller_tk_val = (float)($row['reseller_price'] ?? $purchase_val);
              $reseller_pct_val = isset($row['reseller_markup_percent']) && $row['reseller_markup_percent'] !== null
                ? (float)$row['reseller_markup_percent']
                : calculateMarkupPercent($purchase_val, $reseller_tk_val);

              $sell_pct_val = isset($row['sell_markup_percent']) && $row['sell_markup_percent'] !== null
                ? (float)$row['sell_markup_percent']
                : calculateMarkupPercent($purchase_val, $sell_val);

              $search_text = implode(' ', [
                $row['product_code'] ?? '',
                $row['name'] ?? '',
                $row['category_name'] ?? '',
                $row['size'] ?? '',
                $row['color'] ?? '',
                $full_name,
                $purchase_val,
                $sell_val,
                $discount_val,
                $actual_val,
                $row['stock'] ?? '',
              ]);
              ?>
              <tr id="product-row-<?= $row['id']; ?>" data-search="<?= htmlspecialchars($search_text, ENT_QUOTES); ?>">
                <td>
                  <img src="../uploads/<?= htmlspecialchars($row['main_img'] ?: 'placeholder.jpg'); ?>" class="rounded object-fit-cover product-image-preview" style="width: 45px; height: 45px; cursor: zoom-in;" alt="<?= htmlspecialchars($row['name']); ?>">
                </td>
                <td><span class="badge bg-secondary"><?= htmlspecialchars($row['product_code']); ?></span></td>
                <td class="fw-bold"><?= htmlspecialchars($row['name']); ?></td>
                <td><span class="badge bg-info-subtle text-info border border-info"><?= htmlspecialchars($row['category_name'] ?: 'Uncategorized'); ?></span></td>
                <td>৳<?= number_format($purchase_val, 0); ?></td>
                <td>৳<?= number_format($sell_val, 0); ?></td>
                <td><?= $discount_val; ?>%</td>
                <td class="text-success fw-bold">৳<?= number_format($actual_val, 0); ?></td>
                <td><?= htmlspecialchars($row['size'] ?: 'N/A'); ?></td>
                <td>
                  <?php
                  if (!empty($row['color'])) {
                    $colors = array_map('trim', explode(',', $row['color']));
                    if (count($colors) > 2) {
                      $short_color = implode(', ', array_slice($colors, 0, 2)) . '...';
                      echo '<span title="' . htmlspecialchars($row['color']) . '">' . htmlspecialchars($short_color) . '</span>';
                    } else {
                      echo htmlspecialchars($row['color']);
                    }
                  } else {
                    echo 'N/A';
                  }
                  ?>
                </td>
                <td>
                  <?php
                  $first_word = strtok($full_name, ' ');
                  echo htmlspecialchars($first_word);
                  ?>
                </td>
                <td>
                  <?php if ($row['stock'] > 5): ?>
                    <span class="badge bg-success-subtle text-success border border-success"><?= $row['stock']; ?> Pcs</span>
                  <?php elseif ($row['stock'] > 0): ?>
                    <span class="badge bg-warning-subtle text-warning border border-warning"><?= $row['stock']; ?> Low</span>
                  <?php else: ?>
                    <span class="badge bg-danger-subtle text-danger border border-danger">Out Stock</span>
                  <?php endif; ?>
                </td>
                <td class="text-end">
                  <button class="btn btn-sm btn-outline-warning me-1" data-bs-toggle="modal" data-bs-target="#editProductModal<?= $row['id']; ?>">
                    <i class="bi bi-pencil"></i>
                  </button>

                  <button class="btn btn-sm btn-outline-danger" data-bs-toggle="modal" data-bs-target="#deleteModal<?= $row['id']; ?>">
                    <i class="bi bi-trash"></i>
                  </button>

                  <div class="dropdown d-inline-block ms-1">
                    <button class="btn btn-sm btn-outline-secondary" type="button" data-bs-toggle="dropdown" aria-expanded="false" title="More options">
                      <i class="bi bi-three-dots-vertical"></i>
                    </button>
                    <ul class="dropdown-menu dropdown-menu-end">
                      <?php if ($can_view_product_history): ?>
                      <li>
                        <a class="dropdown-item" href="product_log.php?id=<?= (int)$row['id']; ?>">
                          <i class="bi bi-clock-history me-2 text-secondary"></i>History
                        </a>
                      </li>
                      <?php endif; ?>
                      <li>
                        <a class="dropdown-item" href="stock_count.php?product_id=<?= (int)$row['id']; ?>">
                          <i class="bi bi-clipboard-data me-2 text-primary"></i>Stock Count
                        </a>
                      </li>
                    </ul>
                  </div>

                  <!-- Edit Modal -->
                  <div class="modal fade text-start" id="editProductModal<?= $row['id']; ?>" tabindex="-1">
                    <div class="modal-dialog modal-lg modal-dialog-scrollable modal-fullscreen-sm-down">
                      <div class="modal-content">
                        <form id="editProductForm<?= $row['id']; ?>" class="product-entry-form" enctype="multipart/form-data" onsubmit="submitProductFormWithPhotoCheck(event, 'core/product_edit_core.php', '#editProductModal<?= $row['id']; ?>')">
                          <div class="modal-header">
                            <h5 class="modal-title">Edit Product - <?= htmlspecialchars($row['name']); ?></h5>
                            <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                          </div>
                          <div class="modal-body">
                            <input type="hidden" name="product_id" value="<?= $row['id']; ?>">
                            <input type="hidden" name="old_main_img" value="<?= htmlspecialchars($row['main_img'] ?? ''); ?>">
                            <input type="hidden" name="old_side_img1" value="<?= htmlspecialchars($row['side_img1'] ?? ''); ?>">
                            <input type="hidden" name="old_side_img2" value="<?= htmlspecialchars($row['side_img2'] ?? ''); ?>">
                            <input type="hidden" name="old_side_img3" value="<?= htmlspecialchars($row['side_img3'] ?? ''); ?>">
                            <input type="hidden" name="old_side_img4" value="<?= htmlspecialchars($row['side_img4'] ?? ''); ?>">
                            <input type="hidden" name="old_side_img5" value="<?= htmlspecialchars($row['side_img5'] ?? ''); ?>">

                            <div class="row g-3">
                              <div class="col-md-3">
                                <label class="form-label">Product Code <span class="text-danger">*</span></label>
                                <input type="text" name="product_code" class="form-control step-entry" value="<?= htmlspecialchars($row['product_code']); ?>" required>
                              </div>
                              <div class="col-md-3">
                                <label class="form-label">Product Name <span class="text-danger">*</span></label>
                                <input type="text" name="name" class="form-control step-entry" value="<?= htmlspecialchars($row['name']); ?>" required>
                              </div>
                              <div class="col-md-3">
                                <label class="form-label">Category Name<span class="text-danger">*</span></label>
                                <select name="category_name" class="form-select step-entry" required>
                                  <?php foreach ($categories as $cat): ?>
                                    <option value="<?= htmlspecialchars($cat['name'], ENT_QUOTES, 'UTF-8'); ?>" data-collection="<?= htmlspecialchars((string)($cat['collection_slug'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>" <?= ($cat['name'] === $row['category_name']) ? 'selected' : ''; ?>>
                                      <?= htmlspecialchars($cat['name']); ?>
                                    </option>
                                  <?php endforeach; ?>
                                </select>
                              </div>
                              <div class="col-md-3">
                                <label class="form-label">Stock Quantity <span class="text-danger">*</span></label>
                                <input type="number" name="stock" class="form-control step-entry" value="<?= $row['stock']; ?>" min="0" required>
                              </div>

                              <div class="col-md-2">
                                <label class="form-label">Purchase <span class="text-danger">*</span></label>
                                <input type="number" step="0.01" min="0" name="purchase_price" class="form-control price-purchase-input step-entry" value="<?= $purchase_val; ?>" required>
                              </div>
                              <div class="col-md-3">
                                <label class="form-label">Reseller (% / tk)</label>
                                <div class="d-flex gap-1">
                                  <input type="number" step="0.01" name="reseller_price_percent" class="form-control price-pct-input step-entry" data-target="reseller" value="<?= $reseller_pct_val; ?>" placeholder="%">
                                  <input type="number" step="0.01" min="0" name="reseller_price_tk" class="form-control price-tk-input step-entry" data-target="reseller" value="<?= $reseller_tk_val; ?>" placeholder="tk">
                                </div>
                              </div>
                              <div class="col-md-3">
                                <label class="form-label">Sell (% / tk) <span class="text-danger">*</span></label>
                                <div class="d-flex gap-1">
                                  <input type="number" step="0.01" name="sell_price_percent" class="form-control price-pct-input step-entry" data-target="sell" value="<?= $sell_pct_val; ?>" placeholder="%">
                                  <input type="number" step="0.01" min="0" name="sell_price_tk" class="form-control price-tk-input step-entry" data-target="sell" value="<?= $sell_val; ?>" placeholder="tk">
                                </div>
                              </div>
                              <div class="col-md-2">
                                <label class="form-label">Discount (%)</label>
                                <input type="number" step="0.01" min="0" max="100" name="discount_percent" class="form-control discount-pct-input step-entry" value="<?= $discount_val; ?>">
                              </div>
                              <div class="col-md-2">
                                <label class="form-label">Actual Price</label>
                                <input type="number" step="0.01" min="0" name="actual_price" class="form-control actual-price-input" value="<?= $actual_val; ?>" readonly>
                              </div>

                              <div class="col-md-4">
                                <label class="form-label">Size Options</label>
                                <input type="text" name="size" class="form-control step-entry" value="<?= htmlspecialchars($row['size']); ?>">
                              </div>
                              <div class="col-md-4">
                                <label class="form-label">Product Color</label>
                                <input type="text" name="product_color" class="form-control step-entry" value="<?= htmlspecialchars($row['color'] ?? ''); ?>">
                              </div>

                              <div class="col-md-4">
                                <label class="form-label">Collection Name</label>
                                <select name="collection_name" class="form-select step-entry">
                                  <option value="none" <?= (($row['collection_name'] ?? '') === 'none' || empty($row['collection_name'])) ? 'selected' : ''; ?>>--</option>
                                  <?php foreach ($collection_map as $col => $val): ?>
                                    <option value="<?= $col; ?>" <?= ($col === $row['collection_name']) ? 'selected' : ''; ?>><?= $val; ?></option>
                                  <?php endforeach; ?>
                                </select>
                              </div>
                              <div class="col-md-12">
                                <label class="form-label">Description</label>
                                <textarea name="description" class="form-control step-entry step-last-entry" rows="2"><?= htmlspecialchars($row['description']); ?></textarea>
                              </div>

                              <div class="col-md-6">
                                <label class="form-label">Main Image</label>
                                <div class="d-flex align-items-center gap-2">
                                  <?php if (!empty($row['main_img'])): ?>
                                    <img src="../uploads/<?= htmlspecialchars($row['main_img']); ?>" class="img-thumbnail flex-shrink-0 object-fit-cover product-image-preview" style="width: 45px; height: 45px; cursor: zoom-in;" alt="<?= htmlspecialchars($row['name']); ?>">
                                  <?php endif; ?>
                                  <input type="file" name="main_img" class="form-control" accept="image/*">
                                </div>
                              </div>

                              <div class="col-md-6">
                                <label class="form-label">Side Image 1</label>
                                <div class="d-flex align-items-center gap-2">
                                  <?php if (!empty($row['side_img1'])): ?>
                                    <img src="../uploads/<?= htmlspecialchars($row['side_img1']); ?>" class="img-thumbnail flex-shrink-0 object-fit-cover product-image-preview" style="width: 45px; height: 45px; cursor: zoom-in;" alt="<?= htmlspecialchars($row['name']); ?> - image 1">
                                  <?php endif; ?>
                                  <input type="file" name="side_img1" class="form-control" accept="image/*">
                                </div>
                              </div>

                              <div class="col-md-3">
                                <label class="form-label">Side Image 2</label>
                                <div class="d-flex align-items-center gap-2">
                                  <?php if (!empty($row['side_img2'])): ?>
                                    <img src="../uploads/<?= htmlspecialchars($row['side_img2']); ?>" class="img-thumbnail flex-shrink-0 object-fit-cover product-image-preview" style="width: 38px; height: 38px; cursor: zoom-in;" alt="<?= htmlspecialchars($row['name']); ?> - image 2">
                                  <?php endif; ?>
                                  <input type="file" name="side_img2" class="form-control" accept="image/*">
                                </div>
                              </div>

                              <div class="col-md-3">
                                <label class="form-label">Side Image 3</label>
                                <div class="d-flex align-items-center gap-2">
                                  <?php if (!empty($row['side_img3'])): ?>
                                    <img src="../uploads/<?= htmlspecialchars($row['side_img3']); ?>" class="img-thumbnail flex-shrink-0 object-fit-cover product-image-preview" style="width: 38px; height: 38px; cursor: zoom-in;" alt="<?= htmlspecialchars($row['name']); ?> - image 3">
                                  <?php endif; ?>
                                  <input type="file" name="side_img3" class="form-control" accept="image/*">
                                </div>
                              </div>

                              <div class="col-md-3">
                                <label class="form-label">Side Image 4</label>
                                <div class="d-flex align-items-center gap-2">
                                  <?php if (!empty($row['side_img4'])): ?>
                                    <img src="../uploads/<?= htmlspecialchars($row['side_img4']); ?>" class="img-thumbnail flex-shrink-0 object-fit-cover product-image-preview" style="width: 38px; height: 38px; cursor: zoom-in;" alt="<?= htmlspecialchars($row['name']); ?> - image 4">
                                  <?php endif; ?>
                                  <input type="file" name="side_img4" class="form-control" accept="image/*">
                                </div>
                              </div>

                              <div class="col-md-3">
                                <label class="form-label">Side Image 5</label>
                                <div class="d-flex align-items-center gap-2">
                                  <?php if (!empty($row['side_img5'])): ?>
                                    <img src="../uploads/<?= htmlspecialchars($row['side_img5']); ?>" class="img-thumbnail flex-shrink-0 object-fit-cover product-image-preview" style="width: 38px; height: 38px; cursor: zoom-in;" alt="<?= htmlspecialchars($row['name']); ?> - image 5">
                                  <?php endif; ?>
                                  <input type="file" name="side_img5" class="form-control" accept="image/*">
                                </div>
                              </div>
                            </div>
                          </div>
                          <div class="modal-footer">
                            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                            <button type="submit" class="btn btn-warning submit-btn">Update Product</button>
                          </div>
                        </form>
                      </div>
                    </div>
                  </div>

                  <!-- Delete Modal -->
                  <div class="modal fade text-start" id="deleteModal<?= $row['id']; ?>" tabindex="-1">
                    <div class="modal-dialog modal-dialog-centered">
                      <div class="modal-content">
                        <form id="deleteProductForm<?= $row['id']; ?>" onsubmit="handleAjaxSubmit(event, 'core/product_delete_core.php', '#deleteModal<?= $row['id']; ?>')">
                          <div class="modal-header">
                            <h5 class="modal-title text-danger">Confirm Delete</h5>
                            <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                          </div>
                          <div class="modal-body">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token, ENT_QUOTES, 'UTF-8'); ?>">
                            <input type="hidden" name="product_id" value="<?= $row['id']; ?>">
                            <p class="mb-0">Are you sure you want to delete <strong><?= htmlspecialchars($row['name']); ?></strong>?</p>
                          </div>
                          <div class="modal-footer">
                            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                            <button type="submit" class="btn btn-danger submit-btn">Yes, Delete</button>
                          </div>
                        </form>
                      </div>
                    </div>
                  </div>
                </td>
              </tr>
            <?php endforeach; ?>
            <tr id="productSearchEmpty" class="d-none">
              <td colspan="13" class="text-center text-muted py-4">No matching products found.</td>
            </tr>
          <?php else: ?>
            <tr>
              <td colspan="13" class="text-center py-4 text-muted">No products found.</td>
            </tr>
          <?php endif; ?>
        </tbody>
      </table>
    </div>
  </div>
</div>

<!-- Add Product Modal -->
<div class="modal fade" id="addProductModal" tabindex="-1">
  <div class="modal-dialog modal-lg modal-dialog-scrollable modal-fullscreen-sm-down">
    <div class="modal-content">
      <form id="addProductForm" class="product-entry-form" enctype="multipart/form-data" onsubmit="submitProductFormWithPhotoCheck(event, 'core/product_add_core.php', '#addProductModal')">
        <div class="modal-header">
          <h5 class="modal-title">Add New Product</h5>
          <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
        </div>
        <div class="modal-body">
          <div class="row g-3">
            <div class="col-md-3">
              <label class="form-label">Product Code <span class="text-danger">*</span></label>
              <input type="text" name="product_code" class="form-control step-entry" required placeholder="PROD-101">
            </div>
            <div class="col-md-3">
              <label class="form-label">Product Name <span class="text-danger">*</span></label>
              <input type="text" name="name" class="form-control step-entry" required>
            </div>
            <div class="col-md-3">
              <label class="form-label">Category Name<span class="text-danger">*</span></label>
              <select name="category_name" class="form-select step-entry" required>
                <option value="" selected disabled>Select Category</option>
                <?php foreach ($categories as $cat): ?>
                  <option value="<?= htmlspecialchars($cat['name'], ENT_QUOTES, 'UTF-8'); ?>" data-collection="<?= htmlspecialchars((string)($cat['collection_slug'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>" <?= ($selected_category !== 'all' && strcasecmp($selected_category, (string)$cat['name']) === 0) ? 'selected' : ''; ?>>
                    <?= htmlspecialchars($cat['name']); ?>
                  </option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="col-md-3">
              <label class="form-label">Stock Quantity <span class="text-danger">*</span></label>
              <input type="number" name="stock" class="form-control step-entry" min="0" value="0" required>
            </div>

            <div class="col-md-2">
              <label class="form-label">Purchase Price <span class="text-danger">*</span></label>
              <input type="number" step="0.01" min="0" name="purchase_price" class="form-control price-purchase-input step-entry" placeholder="320" required>
            </div>

            <div class="col-md-3">
              <label class="form-label">Reseller Price (% / tk)</label>
              <div class="d-flex gap-1">
                <input type="number" step="0.01" name="reseller_price_percent" class="form-control price-pct-input step-entry" data-target="reseller" placeholder="%">
                <input type="number" step="0.01" min="0" name="reseller_price_tk" class="form-control price-tk-input step-entry" data-target="reseller" placeholder="tk">
              </div>
            </div>

            <div class="col-md-3">
              <label class="form-label">Sell Price (% / tk) <span class="text-danger">*</span></label>
              <div class="d-flex gap-1">
                <input type="number" step="0.01" name="sell_price_percent" class="form-control price-pct-input step-entry" data-target="sell" placeholder="%">
                <input type="number" step="0.01" min="0" name="sell_price_tk" class="form-control price-tk-input step-entry" data-target="sell" placeholder="tk">
              </div>
            </div>

            <div class="col-md-2">
              <label class="form-label">Discount (%)</label>
              <input type="number" step="0.01" min="0" max="100" name="discount_percent" class="form-control discount-pct-input step-entry" value="0">
            </div>

            <div class="col-md-2">
              <label class="form-label">Actual Price</label>
              <input type="number" step="0.01" min="0" name="actual_price" class="form-control actual-price-input" value="0" readonly>
            </div>

            <div class="col-md-4">
              <label class="form-label">Size Options</label>
              <input type="text" name="size" class="form-control step-entry" placeholder="S, M, L, XL">
            </div>
            <div class="col-md-4">
              <label class="form-label">Product Color</label>
              <input type="text" name="product_color" class="form-control step-entry" placeholder="Red, Blue">
            </div>
            <div class="col-md-4">
              <label class="form-label">Collection Name</label>
              <select name="collection_name" class="form-select step-entry">
                <option value="none">--</option>
                <?php foreach ($collection_map as $col => $val): ?>
                  <option value="<?= $col; ?>"><?= $val; ?></option>
                <?php endforeach; ?>
              </select>
            </div>

            <div class="col-md-12">
              <label class="form-label">Description</label>
              <textarea name="description" class="form-control step-entry step-last-entry" rows="2"></textarea>
            </div>

            <div class="col-md-6">
              <label class="form-label">Main Image</label>
              <input type="file" name="main_img" class="form-control" accept="image/*">
            </div>
            <div class="col-md-6">
              <label class="form-label">Side Image 1</label>
              <input type="file" name="side_img1" class="form-control" accept="image/*">
            </div>
            <div class="col-md-3">
              <label class="form-label">Side Image 2</label>
              <input type="file" name="side_img2" class="form-control" accept="image/*">
            </div>
            <div class="col-md-3">
              <label class="form-label">Side Image 3</label>
              <input type="file" name="side_img3" class="form-control" accept="image/*">
            </div>
            <div class="col-md-3">
              <label class="form-label">Side Image 4</label>
              <input type="file" name="side_img4" class="form-control" accept="image/*">
            </div>
            <div class="col-md-3">
              <label class="form-label">Side Image 5</label>
              <input type="file" name="side_img5" class="form-control" accept="image/*">
            </div>
          </div>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
          <button type="submit" class="btn btn-primary submit-btn">Save Product</button>
        </div>
      </form>
    </div>
  </div>
</div>

<!-- Without Photo Confirmation Modal (Yes / No) -->
<div class="modal fade" id="withoutPhotoConfirmModal" tabindex="-1" aria-hidden="true" data-bs-backdrop="static">
  <div class="modal-dialog modal-dialog-centered modal-sm">
    <div class="modal-content border-0 shadow">
      <div class="modal-header bg-warning-subtle">
        <h6 class="modal-title fw-bold text-dark">
          <i class="bi bi-exclamation-triangle-fill text-warning me-2"></i>Confirm
        </h6>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body text-center py-3">
        <p class="mb-0 fw-medium">You want product add without photo?</p>
      </div>
      <div class="modal-footer justify-content-center gap-2">
        <button type="button" class="btn btn-secondary px-4" id="withoutPhotoNoBtn" data-bs-dismiss="modal">No</button>
        <button type="button" class="btn btn-primary px-4" id="withoutPhotoYesBtn">Yes</button>
      </div>
    </div>
  </div>
</div>

<?php include_once 'includes/footer.php'; ?>

<script>
// 1. Live Table Search
function searchProductTable() {
  const input = document.getElementById('productSearchInput');
  const productRows = document.querySelectorAll('tr[id^="product-row-"]');
  const emptyState = document.getElementById('productSearchEmpty');
  const query = (input?.value || '').trim().toLocaleLowerCase();
  let visibleCount = 0;

  productRows.forEach(row => {
    const matches = (row.dataset.search || '').toLocaleLowerCase().includes(query);
    row.style.display = matches ? '' : 'none';
    if (matches) visibleCount++;
  });

  if (emptyState) {
    emptyState.classList.toggle('d-none', visibleCount > 0 || productRows.length === 0);
  }
}

// 2. Category Filter Redirect (All or Selected Category)
function filterByCategory(categoryValue) {
  const url = new URL(window.location.href);
  if (!categoryValue || categoryValue.toLowerCase() === 'all') {
    url.searchParams.set('category', 'all');
  } else {
    url.searchParams.set('category', categoryValue);
  }
  window.location.href = url.toString();
}

// 3. Price (% / tk) & Actual Price (sell - discount%) Auto-Calculation
function formatNumberClean(num) {
  if (!Number.isFinite(num)) return '';
  const rounded = Math.round(num * 100) / 100;
  return Number.isInteger(rounded) ? String(rounded) : rounded.toFixed(2);
}

function updateActualPriceInContainer(container) {
  if (!container) return;
  const sellTkEl = container.querySelector('.price-tk-input[data-target="sell"]');
  const discountEl = container.querySelector('.discount-pct-input');
  const actualEl = container.querySelector('.actual-price-input');
  if (!sellTkEl || !discountEl || !actualEl) return;

  const sellPrice = parseFloat(sellTkEl.value);
  const discountPct = parseFloat(discountEl.value);

  if (Number.isNaN(sellPrice)) {
    actualEl.value = '0';
    return;
  }

  const validDiscount = Number.isNaN(discountPct) ? 0 : discountPct;
  const actualPrice = Math.max(0, sellPrice - (sellPrice * validDiscount) / 100);
  actualEl.value = formatNumberClean(actualPrice);
}

document.addEventListener('input', function (e) {
  const target = e.target;
  const container = target.closest('.modal-body') || document;
  const purchaseEl = container.querySelector('.price-purchase-input');
  const purchase = parseFloat(purchaseEl?.value || '0');

  if (target.classList.contains('price-pct-input')) {
    const group = target.dataset.target;
    const tkEl = container.querySelector(`.price-tk-input[data-target="${group}"]`);
    const pct = parseFloat(target.value);

    if (tkEl && !Number.isNaN(pct)) {
      const calcTk = Math.max(0, purchase + (purchase * pct) / 100);
      tkEl.value = formatNumberClean(calcTk);
      if (group === 'sell') {
        updateActualPriceInContainer(container);
      }
    }
  } else if (target.classList.contains('price-tk-input')) {
    const group = target.dataset.target;
    const pctEl = container.querySelector(`.price-pct-input[data-target="${group}"]`);
    const tk = parseFloat(target.value);

    if (pctEl && !Number.isNaN(tk) && purchase > 0) {
      const calcPct = ((tk - purchase) / purchase) * 100;
      pctEl.value = formatNumberClean(calcPct);
    }
    if (group === 'sell') {
      updateActualPriceInContainer(container);
    }
  } else if (target.classList.contains('price-purchase-input')) {
    const newPurchase = parseFloat(target.value) || 0;
    ['reseller', 'sell'].forEach(group => {
      const pctEl = container.querySelector(`.price-pct-input[data-target="${group}"]`);
      const tkEl = container.querySelector(`.price-tk-input[data-target="${group}"]`);
      if (pctEl && tkEl && pctEl.value !== '') {
        const pct = parseFloat(pctEl.value);
        if (!Number.isNaN(pct)) {
          const calcTk = Math.max(0, newPurchase + (newPurchase * pct) / 100);
          tkEl.value = formatNumberClean(calcTk);
          if (group === 'sell') {
            updateActualPriceInContainer(container);
          }
        }
      }
    });
  } else if (target.classList.contains('discount-pct-input')) {
    updateActualPriceInContainer(container);
  }
});

// 4. Step-by-step Enter Navigation (Product Code -> Description) & Without Photo Confirmation
let pendingPhotoSubmitContext = null;

document.querySelectorAll('select[name="category_name"]').forEach(categorySelect => {
  categorySelect.addEventListener('change', () => {
    const collectionSelect = categorySelect.form?.querySelector('select[name="collection_name"]');
    const categoryOption = categorySelect.selectedOptions[0];
    if (collectionSelect && categoryOption) {
      collectionSelect.value = categoryOption.dataset.collection || 'none';
    }
  });
});

const addProductCategory = document.querySelector('#addProductForm select[name="category_name"]');
if (addProductCategory && addProductCategory.value) {
  addProductCategory.dispatchEvent(new Event('change'));
}

function formHasMainImage(form) {
  const fileInput = form.querySelector('input[name="main_img"]');
  const oldImgInput = form.querySelector('input[name="old_main_img"]');
  const hasNewFile = !!(fileInput && fileInput.files && fileInput.files.length > 0);
  const hasExistingFile = !!(oldImgInput && oldImgInput.value.trim() !== '');
  return hasNewFile || hasExistingFile;
}

function submitProductFormWithPhotoCheck(event, url, modalSelector) {
  event.preventDefault();
  const form = event.target;

  if (!form.checkValidity()) {
    form.reportValidity();
    return;
  }

  if (form.dataset.confirmedWithoutPhoto === '1') {
    delete form.dataset.confirmedWithoutPhoto;
    handleAjaxSubmit(event, url, modalSelector);
    return;
  }

  if (!formHasMainImage(form)) {
    pendingPhotoSubmitContext = { form, url, modalSelector };
    const confirmModalEl = document.getElementById('withoutPhotoConfirmModal');
    const confirmModal = bootstrap.Modal.getOrCreateInstance(confirmModalEl);
    confirmModal.show();
    return;
  }

  handleAjaxSubmit(event, url, modalSelector);
}
document.addEventListener('keydown', function (e) {
  if (e.key !== 'Enter') return;

  const target = e.target;
  const form = target.closest('form.product-entry-form');
  if (!form) return;

  if (target.tagName === 'TEXTAREA' && e.shiftKey) {
    return;
  }

  if (target.classList.contains('step-entry')) {
    e.preventDefault();

    const steps = Array.from(form.querySelectorAll('.step-entry')).filter(el => !el.disabled && !el.readOnly);
    const currentIndex = steps.indexOf(target);

    // Reseller বা Sell-এর % ঘরে থাকলে: ভ্যালু দিলে tk ঘর স্কিপ করে পরের ফিল্ডে যাবে, খালি রাখলে tk ঘরে যাবে
    if (target.classList.contains('price-pct-input')) {
      const group = target.dataset.target;
      const tkEl = form.querySelector(`.price-tk-input[data-target="${group}"]`);
      const hasPercentValue = target.value.trim() !== '';

      if (hasPercentValue && tkEl) {
        const tkIndex = steps.indexOf(tkEl);
        const afterTkEl = steps[tkIndex + 1];
        if (afterTkEl) {
          afterTkEl.focus();
          if (typeof afterTkEl.select === 'function' && afterTkEl.tagName === 'INPUT') {
            afterTkEl.select();
          }
          return;
        }
      } else if (tkEl) {
        tkEl.focus();
        if (typeof tkEl.select === 'function') {
          tkEl.select();
        }
        return;
      }
    }

    if (!target.classList.contains('step-last-entry') && currentIndex > -1 && currentIndex < steps.length - 1) {
      const nextEl = steps[currentIndex + 1];
      nextEl.focus();
      if (typeof nextEl.select === 'function' && nextEl.tagName === 'INPUT') {
        nextEl.select();
      }
      return;
    }

    if (target.classList.contains('step-last-entry')) {
      form.requestSubmit();
    }
  }
});

document.getElementById('withoutPhotoYesBtn')?.addEventListener('click', function () {
  const confirmModalEl = document.getElementById('withoutPhotoConfirmModal');
  const confirmModal = bootstrap.Modal.getInstance(confirmModalEl);
  if (confirmModal) {
    confirmModal.hide();
  }

  if (pendingPhotoSubmitContext) {
    const { form } = pendingPhotoSubmitContext;
    pendingPhotoSubmitContext = null;
    form.dataset.confirmedWithoutPhoto = '1';
    form.requestSubmit();
  }
});

document.getElementById('withoutPhotoNoBtn')?.addEventListener('click', function () {
  pendingPhotoSubmitContext = null;
});
</script>