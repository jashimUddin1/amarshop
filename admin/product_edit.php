<?php
require_once 'auth/config.php';
require_admin();

$product_id = isset($_GET['id']) ? (int)$_GET['id'] : (int)($_POST['id'] ?? 0);

if ($product_id <= 0) {
    $_SESSION['error'] = "Invalid product ID.";
    header("Location: categories.php");
    exit;
}

// Fetch existing product
$stmt = $pdo->prepare("SELECT * FROM products WHERE id = :id AND deleted_at IS NULL LIMIT 1");
$stmt->execute(['id' => $product_id]);
$product = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$product) {
    $_SESSION['error'] = "Product not found.";
    header("Location: categories.php");
    exit;
}

// Fetch categories for dropdown
$cat_stmt = $pdo->query("SELECT name FROM categories ORDER BY name ASC");
$categories = $cat_stmt->fetchAll(PDO::FETCH_COLUMN);

$upload_dir = '../uploads/';
$allowed_ext = ['jpg', 'jpeg', 'png', 'webp', 'gif'];

function handleProductImageUpload(string $field_name, string $upload_dir, array $allowed_ext, ?string $current_file): ?string
{
    if (!isset($_FILES[$field_name]) || $_FILES[$field_name]['error'] === UPLOAD_ERR_NO_FILE) {
        return $current_file;
    }

    if ($_FILES[$field_name]['error'] !== UPLOAD_ERR_OK) {
        throw new RuntimeException("Error uploading file for {$field_name}.");
    }

    $original_name = $_FILES[$field_name]['name'];
    $ext = strtolower(pathinfo($original_name, PATHINFO_EXTENSION));

    if (!in_array($ext, $allowed_ext, true)) {
        throw new RuntimeException("Invalid image format for {$field_name}. Allowed: JPG, JPEG, PNG, WEBP, GIF.");
    }

    if (!is_dir($upload_dir)) {
        mkdir($upload_dir, 0755, true);
    }

    $new_filename = time() . '_' . bin2hex(random_bytes(5)) . '.' . $ext;
    $destination = rtrim($upload_dir, '/\\') . DIRECTORY_SEPARATOR . $new_filename;

    if (!move_uploaded_file($_FILES[$field_name]['tmp_name'], $destination)) {
        throw new RuntimeException("Failed to move uploaded file for {$field_name}.");
    }

    return $new_filename;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $product_code   = trim($_POST['product_code'] ?? '');
        $name           = trim($_POST['name'] ?? '');
        $category_name  = trim($_POST['category_name'] ?? '');
        $purchase_price = (float)($_POST['purchase_price'] ?? 0);
        $sell_price     = (float)($_POST['sell_price'] ?? 0);
        $discount_pct   = (float)($_POST['discount_percent'] ?? 0);
        $stock          = (int)($_POST['stock'] ?? 0);
        $size           = trim($_POST['size'] ?? '');
        $color          = trim($_POST['color'] ?? '');
        $collection     = trim($_POST['collection_name'] ?? '');
        $description    = trim($_POST['description'] ?? '');

        if ($product_code === '' || $name === '' || $category_name === '') {
            throw new RuntimeException("Product Code, Name, and Category are required.");
        }

        if ($purchase_price < 0 || $sell_price < 0 || $discount_pct < 0 || $stock < 0) {
            throw new RuntimeException("Prices, discount, and stock cannot be negative.");
        }

        // Check duplicate product_code on other products
        $dup_stmt = $pdo->prepare("SELECT id FROM products WHERE product_code = :code AND id != :id AND deleted_at IS NULL LIMIT 1");
        $dup_stmt->execute(['code' => $product_code, 'id' => $product_id]);
        if ($dup_stmt->fetch()) {
            throw new RuntimeException("Another product already uses the code '{$product_code}'.");
        }

        $main_img   = handleProductImageUpload('main_img', $upload_dir, $allowed_ext, $product['main_img']);
        $side_img1  = handleProductImageUpload('side_img1', $upload_dir, $allowed_ext, $product['side_img1']);
        $side_img2  = handleProductImageUpload('side_img2', $upload_dir, $allowed_ext, $product['side_img2']);
        $side_img3  = handleProductImageUpload('side_img3', $upload_dir, $allowed_ext, $product['side_img3']);
        $side_img4  = handleProductImageUpload('side_img4', $upload_dir, $allowed_ext, $product['side_img4']);
        $side_img5  = handleProductImageUpload('side_img5', $upload_dir, $allowed_ext, $product['side_img5']);

        $updated_by = $_SESSION['user_id'] ?? ($_SESSION['admin_id'] ?? $product['updated_by']);
        $updated_at = date('Y-m-d H:i:s');

        $update_stmt = $pdo->prepare("
            UPDATE products SET
                product_code = :product_code,
                name = :name,
                category_name = :category_name,
                purchase_price = :purchase_price,
                sell_price = :sell_price,
                discount_percent = :discount_percent,
                description = :description,
                size = :size,
                color = :color,
                collection_name = :collection_name,
                stock = :stock,
                main_img = :main_img,
                side_img1 = :side_img1,
                side_img2 = :side_img2,
                side_img3 = :side_img3,
                side_img4 = :side_img4,
                side_img5 = :side_img5,
                updated_by = :updated_by,
                updated_at = :updated_at
            WHERE id = :id
        ");

        $update_stmt->execute([
            'product_code'     => $product_code,
            'name'             => $name,
            'category_name'    => $category_name,
            'purchase_price'   => number_format($purchase_price, 2, '.', ''),
            'sell_price'       => number_format($sell_price, 2, '.', ''),
            'discount_percent' => number_format($discount_pct, 2, '.', ''),
            'description'      => $description,
            'size'             => $size,
            'color'            => $color,
            'collection_name'  => $collection,
            'stock'            => $stock,
            'main_img'         => $main_img,
            'side_img1'        => $side_img1,
            'side_img2'        => $side_img2,
            'side_img3'        => $side_img3,
            'side_img4'        => $side_img4,
            'side_img5'        => $side_img5,
            'updated_by'       => $updated_by,
            'updated_at'       => $updated_at,
            'id'               => $product_id,
        ]);

        $_SESSION['success'] = "Product '{$name}' updated successfully.";
        $redirect_cat = urlencode(strtolower(trim($category_name)));
        header("Location: category_details.php?category={$redirect_cat}");
        exit;
    } catch (Throwable $e) {
        $_SESSION['error'] = $e->getMessage();
        header("Location: product_edit.php?id={$product_id}");
        exit;
    }
}

$page_title = "Edit Product - " . htmlspecialchars($product['name']);
$current_page = "category";

$back_cat_url = 'category_details.php?category=' . urlencode(strtolower(trim($product['category_name'] ?? '')));

include_once 'includes/header.php';
?>

<div class="my-4 px-2 flex-shrink-0">
  <div class="d-flex justify-content-between align-items-center gap-3 flex-wrap">
    <a href="<?= $back_cat_url; ?>" class="btn btn-outline-secondary">
      <i class="bi bi-arrow-left"></i> Back to Category
    </a>
    <h2 class="h3 mb-0 text-center flex-grow-1">Edit Product</h2>
    <div style="width: 155px;" class="d-none d-md-block"></div>
  </div>
</div>

<?php if (isset($_SESSION['error'])): ?>
  <div class="alert alert-danger alert-dismissible fade show mx-2" role="alert">
    <?= htmlspecialchars($_SESSION['error']); unset($_SESSION['error']); ?>
    <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
  </div>
<?php endif; ?>

<div class="card border-0 shadow-sm mx-2 mb-4">
  <div class="card-body p-4">
    <form method="POST" action="product_edit.php?id=<?= (int)$product['id']; ?>" enctype="multipart/form-data">
      <input type="hidden" name="id" value="<?= (int)$product['id']; ?>">

      <div class="row g-3">
        <div class="col-md-4">
          <label class="form-label">Product Code <span class="text-danger">*</span></label>
          <input type="text" name="product_code" class="form-control" value="<?= htmlspecialchars($product['product_code'] ?? ''); ?>" required>
        </div>

        <div class="col-md-4">
          <label class="form-label">Product Name <span class="text-danger">*</span></label>
          <input type="text" name="name" class="form-control" value="<?= htmlspecialchars($product['name'] ?? ''); ?>" required>
        </div>

        <div class="col-md-4">
          <label class="form-label">Category <span class="text-danger">*</span></label>
          <select name="category_name" class="form-select" required>
            <?php
              $current_cat = $product['category_name'] ?? '';
              $has_current = false;
              foreach ($categories as $cat_name):
                if (strcasecmp($cat_name, $current_cat) === 0) {
                    $has_current = true;
                }
            ?>
              <option value="<?= htmlspecialchars($cat_name); ?>" <?= strcasecmp($cat_name, $current_cat) === 0 ? 'selected' : ''; ?>>
                <?= htmlspecialchars($cat_name); ?>
              </option>
            <?php endforeach; ?>
            <?php if (!$has_current && $current_cat !== ''): ?>
              <option value="<?= htmlspecialchars($current_cat); ?>" selected>
                <?= htmlspecialchars($current_cat); ?>
              </option>
            <?php endif; ?>
          </select>
        </div>

        <div class="col-md-3">
          <label class="form-label">Purchase Price <span class="text-danger">*</span></label>
          <input type="number" step="0.01" min="0" name="purchase_price" id="purchasePrice" class="form-control" value="<?= htmlspecialchars($product['purchase_price'] ?? '0.00'); ?>" oninput="calculateTotalPreview()" required>
        </div>

        <div class="col-md-3">
          <label class="form-label">Sell Price <span class="text-danger">*</span></label>
          <input type="number" step="0.01" min="0" name="sell_price" class="form-control" value="<?= htmlspecialchars($product['sell_price'] ?? '0.00'); ?>" required>
        </div>

        <div class="col-md-3">
          <label class="form-label">Discount (%)</label>
          <input type="number" step="0.01" min="0" max="100" name="discount_percent" class="form-control" value="<?= htmlspecialchars($product['discount_percent'] ?? '0.00'); ?>">
        </div>

        <div class="col-md-3">
          <label class="form-label">Stock Quantity <span class="text-danger">*</span></label>
          <input type="number" min="0" name="stock" id="stockQty" class="form-control" value="<?= (int)($product['stock'] ?? 0); ?>" oninput="calculateTotalPreview()" required>
        </div>

        <div class="col-12">
          <div class="alert alert-light border mb-0 py-2">
            <strong>Calculated Total Purchase Value:</strong>
            <span id="totalPurchasePreview" class="text-success fw-bold">
              <?= number_format(((float)($product['purchase_price'] ?? 0)) * ((int)($product['stock'] ?? 0)), 2); ?>
            </span>
          </div>
        </div>

        <div class="col-md-4">
          <label class="form-label">Size</label>
          <input type="text" name="size" class="form-control" value="<?= htmlspecialchars($product['size'] ?? ''); ?>" placeholder="e.g. Standard, XL">
        </div>

        <div class="col-md-4">
          <label class="form-label">Color</label>
          <input type="text" name="color" class="form-control" value="<?= htmlspecialchars($product['color'] ?? ''); ?>" placeholder="e.g. Multi, Blue">
        </div>

        <div class="col-md-4">
          <label class="form-label">Collection Name</label>
          <input type="text" name="collection_name" class="form-control" value="<?= htmlspecialchars($product['collection_name'] ?? ''); ?>" placeholder="e.g. new_arrivals">
        </div>

        <div class="col-12">
          <label class="form-label">Description</label>
          <textarea name="description" rows="3" class="form-control"><?= htmlspecialchars($product['description'] ?? ''); ?></textarea>
        </div>

        <div class="col-md-6">
          <label class="form-label">Main Image</label>
          <input type="file" name="main_img" class="form-control" accept=".jpg,.jpeg,.png,.webp,.gif">
          <?php if (!empty($product['main_img'])): ?>
            <div class="mt-2 d-flex align-items-center gap-2">
              <img src="../uploads/<?= htmlspecialchars($product['main_img']); ?>" alt="Main image" style="width: 64px; height: 64px; object-fit: cover; border-radius: 4px;" onerror="this.src='../uploads/categories/default-avatar.svg';">
              <small class="text-muted"><?= htmlspecialchars($product['main_img']); ?></small>
            </div>
          <?php endif; ?>
        </div>

        <?php for ($i = 1; $i <= 5; $i++): $side_col = "side_img{$i}"; ?>
          <div class="col-md-6">
            <label class="form-label">Side Image <?= $i; ?></label>
            <input type="file" name="<?= $side_col; ?>" class="form-control" accept=".jpg,.jpeg,.png,.webp,.gif">
            <?php if (!empty($product[$side_col])): ?>
              <div class="mt-2 d-flex align-items-center gap-2">
                <img src="../uploads/<?= htmlspecialchars($product[$side_col]); ?>" alt="Side image <?= $i; ?>" style="width: 50px; height: 50px; object-fit: cover; border-radius: 4px;" onerror="this.style.display='none';">
                <small class="text-muted"><?= htmlspecialchars($product[$side_col]); ?></small>
              </div>
            <?php endif; ?>
          </div>
        <?php endfor; ?>
      </div>

      <div class="d-flex justify-content-end gap-2 mt-4">
        <a href="<?= $back_cat_url; ?>" class="btn btn-secondary">Cancel</a>
        <button type="submit" class="btn btn-success">
          <i class="bi bi-check-lg"></i> Update Product
        </button>
      </div>
    </form>
  </div>
</div>

<script>
function calculateTotalPreview() {
  const purchase = parseFloat(document.getElementById('purchasePrice').value) || 0;
  const stock = parseInt(document.getElementById('stockQty').value, 10) || 0;
  const total = (purchase * stock).toFixed(2);
  document.getElementById('totalPurchasePreview').textContent = total;
}
</script>

<?php include_once 'includes/footer.php'; ?>