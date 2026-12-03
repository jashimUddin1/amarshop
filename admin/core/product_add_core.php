<?php
// admin/products/core/product_add_core.php
header('Content-Type: application/json');

require_once '../auth/config.php';
require_once __DIR__ . '/../../core/reseller.php';
require_admin();
ensure_reseller_tables($pdo);

$response = ['status' => 'error', 'message' => 'Something went wrong!'];

function resolvePriceAndPercent(float $purchasePrice, ?float $percentInput, ?float $tkInput): array
{
    if ($percentInput !== null) {
        $percent = round($percentInput, 2);
        $amount  = round($purchasePrice + ($purchasePrice * ($percent / 100)), 2);
        return ['percent' => $percent, 'amount' => max(0, $amount)];
    }

    if ($tkInput !== null) {
        $amount  = round($tkInput, 2);
        $percent = $purchasePrice > 0
            ? round((($amount - $purchasePrice) / $purchasePrice) * 100, 2)
            : 0.0;
        return ['percent' => $percent, 'amount' => max(0, $amount)];
    }

    return ['percent' => 0.0, 'amount' => round($purchasePrice, 2)];
}

function parseOptionalFloat(string $key)
{
    if (!isset($_POST[$key])) {
        return null;
    }
    $raw = trim((string)$_POST[$key]);
    if ($raw === '') {
        return null;
    }
    $val = filter_var($raw, FILTER_VALIDATE_FLOAT);
    return $val === false ? false : (float)$val;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $current_user_id = (int)($_SESSION['user_id'] ?? 0);

    if ($current_user_id <= 0) {
        http_response_code(401);

        echo json_encode([
            'status' => 'error',
            'message' => 'Unauthorized access.'
        ]);

        exit;
    }

    $product_code    = trim($_POST['product_code'] ?? '');
    $name            = trim($_POST['name'] ?? '');
    $category_name   = trim($_POST['category_name'] ?? '');
    $purchase_raw    = filter_var(trim((string)($_POST['purchase_price'] ?? '')), FILTER_VALIDATE_FLOAT);
    $discount_raw    = trim((string)($_POST['discount_percent'] ?? '0'));
    $discount_parsed = ($discount_raw === '') ? 0.0 : filter_var($discount_raw, FILTER_VALIDATE_FLOAT);

    $reseller_pct_in = parseOptionalFloat('reseller_price_percent');
    $reseller_tk_in  = parseOptionalFloat('reseller_price_tk');
    $sell_pct_in     = parseOptionalFloat('sell_price_percent');
    $sell_tk_in      = parseOptionalFloat('sell_price_tk');

    if (
        $purchase_raw === false ||
        $discount_parsed === false ||
        $reseller_pct_in === false ||
        $reseller_tk_in === false ||
        $sell_pct_in === false ||
        $sell_tk_in === false
    ) {
        echo json_encode([
            'status'  => 'error',
            'message' => 'Please enter valid numbers for purchase price, reseller/sell (% or tk), and discount.'
        ]);
        exit;
    }

    if ($sell_pct_in === null && $sell_tk_in === null) {
        echo json_encode([
            'status'  => 'error',
            'message' => 'Please enter Sell Price (% or tk).'
        ]);
        exit;
    }

    $purchase_price   = round((float)$purchase_raw, 2);
    $discount_percent = round((float)$discount_parsed, 2);

    $reseller = resolvePriceAndPercent($purchase_price, $reseller_pct_in, $reseller_tk_in);
    $sell     = resolvePriceAndPercent($purchase_price, $sell_pct_in, $sell_tk_in);

    $reseller_markup_percent = $reseller['percent'];
    $reseller_price          = $reseller['amount'];
    $sell_markup_percent     = $sell['percent'];
    $sell_price              = $sell['amount'];

    $description     = trim($_POST['description'] ?? '');
    $size            = trim($_POST['size'] ?? '');
    $color           = trim($_POST['product_color'] ?? '');
    $stock           = (int)($_POST['stock'] ?? 0);
    $collection_name = trim($_POST['collection_name'] ?? '');

    function uploadImg(string $file_key): ?string
    {
        if (isset($_FILES[$file_key]) && $_FILES[$file_key]['error'] === UPLOAD_ERR_OK) {
            if ((int)$_FILES[$file_key]['size'] > 5 * 1024 * 1024) {
                return null;
            }
            $image_info = @getimagesize($_FILES[$file_key]['tmp_name']);
            if (!is_array($image_info) || !in_array($image_info['mime'] ?? '', ['image/jpeg', 'image/png', 'image/webp'], true)) {
                return null;
            }
            $ext = strtolower(pathinfo($_FILES[$file_key]['name'], PATHINFO_EXTENSION));
            $allowed_ext = ['jpg', 'jpeg', 'png', 'webp'];

            if (in_array($ext, $allowed_ext, true)) {
                $filename = time() . '_' . uniqid() . '.' . $ext;
                $upload_dir = '../../uploads/';
                if (!is_dir($upload_dir)) {
                    mkdir($upload_dir, 0777, true);
                }
                if (move_uploaded_file($_FILES[$file_key]['tmp_name'], $upload_dir . $filename)) {
                    return $filename;
                }
            }
        }
        return null;
    }

    $main_img  = uploadImg('main_img');
    $side_img1 = uploadImg('side_img1');
    $side_img2 = uploadImg('side_img2');
    $side_img3 = uploadImg('side_img3');
    $side_img4 = uploadImg('side_img4');
    $side_img5 = uploadImg('side_img5');

    if (empty($product_code) || empty($name) || empty($category_name)) {
        echo json_encode([
            'status'  => 'error',
            'message' => 'Please fill all required fields (Product Code, Name, Category).'
        ]);
        exit;
    }

    try {
        $pdo->beginTransaction();

        $sql = "INSERT INTO products (
            product_code, name, category_name, purchase_price, reseller_markup_percent, sell_markup_percent,
            reseller_price, sell_price, discount_percent,
            description, size, color, stock, collection_name, main_img, side_img1, side_img2, side_img3,
            side_img4, side_img5, created_by
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";

        $stmt = $pdo->prepare($sql);
        $stmt->execute([
            $product_code,
            $name,
            $category_name,
            $purchase_price,
            $reseller_markup_percent,
            $sell_markup_percent,
            $reseller_price,
            $sell_price,
            $discount_percent,
            $description,
            $size,
            $color,
            $stock,
            $collection_name,
            $main_img,
            $side_img1,
            $side_img2,
            $side_img3,
            $side_img4,
            $side_img5,
            $current_user_id
        ]);

        $new_product_id = (int)$pdo->lastInsertId();

        $newSnapshot = [
            'product_code'    => $product_code,
            'name'            => $name,
            'category_name'   => $category_name,
            'purchase_price'  => $purchase_price,
            'reseller_price'  => $reseller_price,
            'sell_price'      => $sell_price,
            'discount_percent' => $discount_percent,
            'stock'           => $stock,
            'size'            => $size,
            'color'           => $color,
            'collection_name' => $collection_name,
            'main_img'        => $main_img,
        ];

        $logStmt = $pdo->prepare(
            "INSERT INTO product_log (product_id, admin_id, action, old, new) VALUES (?, ?, 'create', NULL, ?)"
        );
        $logStmt->execute([
            $new_product_id,
            $current_user_id,
            json_encode($newSnapshot, JSON_UNESCAPED_UNICODE)
        ]);

        $pdo->commit();

        $_SESSION['status'] = "Product Added Successfully!";
        $_SESSION['status_type'] = "success";

        $response = ['status' => 'success', 'message' => 'Product Added Successfully!'];
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $response = ['status' => 'error', 'message' => 'Database Error: ' . $e->getMessage()];
    }
}

echo json_encode($response);
exit;
