<?php
// admin/products/core/product_edit_core.php
header('Content-Type: application/json');

require_once '../auth/config.php';
require_once __DIR__ . '/../../core/reseller.php';
require_admin();
ensure_reseller_tables($pdo);

$response = ['status' => 'error', 'message' => 'Something went wrong!'];

function resolveEditPriceAndPercent(float $purchasePrice, ?float $percentInput, ?float $tkInput, float $fallbackAmount): array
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

    $percent = $purchasePrice > 0
        ? round((($fallbackAmount - $purchasePrice) / $purchasePrice) * 100, 2)
        : 0.0;
    return ['percent' => $percent, 'amount' => max(0, round($fallbackAmount, 2))];
}

function parseEditOptionalFloat(string $key)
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

    $product_id    = (int)($_POST['product_id'] ?? 0);
    $product_code  = trim($_POST['product_code'] ?? '');
    $name          = trim($_POST['name'] ?? '');
    $category_name = trim($_POST['category_name'] ?? '');
    $purchase_raw  = filter_var(trim((string)($_POST['purchase_price'] ?? '')), FILTER_VALIDATE_FLOAT);
    $discount_raw  = trim((string)($_POST['discount_percent'] ?? '0'));
    $discount_val  = ($discount_raw === '') ? 0.0 : filter_var($discount_raw, FILTER_VALIDATE_FLOAT);

    $reseller_pct_in = parseEditOptionalFloat('reseller_price_percent');
    $reseller_tk_in  = parseEditOptionalFloat('reseller_price_tk');
    $sell_pct_in     = parseEditOptionalFloat('sell_price_percent');
    $sell_tk_in      = parseEditOptionalFloat('sell_price_tk');

    if (
        $product_id <= 0 ||
        $purchase_raw === false ||
        $discount_val === false ||
        $reseller_pct_in === false ||
        $reseller_tk_in === false ||
        $sell_pct_in === false ||
        $sell_tk_in === false
    ) {
        http_response_code(400);
        echo json_encode(['status' => 'error', 'message' => 'Enter valid purchase price, reseller/sell (% or tk) and discount values.']);
        exit;
    }

    if (empty($product_code) || empty($name) || empty($category_name)) {
        http_response_code(400);
        echo json_encode(['status' => 'error', 'message' => 'Product Code, Name, and Category are required.']);
        exit;
    }

    try {
        $existingStmt = $pdo->prepare("SELECT * FROM products WHERE id = ?");
        $existingStmt->execute([$product_id]);
        $existing = $existingStmt->fetch(PDO::FETCH_ASSOC);

        if (!$existing) {
            http_response_code(404);
            echo json_encode(['status' => 'error', 'message' => 'Product not found.']);
            exit;
        }

        $purchase_price   = round((float)$purchase_raw, 2);
        $discount_percent = round((float)$discount_val, 2);

        $reseller = resolveEditPriceAndPercent(
            $purchase_price,
            $reseller_pct_in,
            $reseller_tk_in,
            (float)($existing['reseller_price'] ?? $purchase_price)
        );
        $sell = resolveEditPriceAndPercent(
            $purchase_price,
            $sell_pct_in,
            $sell_tk_in,
            (float)($existing['sell_price'] ?? $purchase_price)
        );

        $description     = trim($_POST['description'] ?? '');
        $size            = trim($_POST['size'] ?? '');
        $color           = trim($_POST['product_color'] ?? '');
        $stock           = (int)($_POST['stock'] ?? 0);
        $collection_name = trim($_POST['collection_name'] ?? '');

        function uploadEditImg(string $file_key): ?string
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

        $old_main  = trim((string)($_POST['old_main_img'] ?? ''));
        $old_side1 = trim((string)($_POST['old_side_img1'] ?? ''));
        $old_side2 = trim((string)($_POST['old_side_img2'] ?? ''));
        $old_side3 = trim((string)($_POST['old_side_img3'] ?? ''));
        $old_side4 = trim((string)($_POST['old_side_img4'] ?? ''));
        $old_side5 = trim((string)($_POST['old_side_img5'] ?? ''));

        $main_img  = uploadEditImg('main_img')  ?? ($old_main !== '' ? $old_main : null);
        $side_img1 = uploadEditImg('side_img1') ?? ($old_side1 !== '' ? $old_side1 : null);
        $side_img2 = uploadEditImg('side_img2') ?? ($old_side2 !== '' ? $old_side2 : null);
        $side_img3 = uploadEditImg('side_img3') ?? ($old_side3 !== '' ? $old_side3 : null);
        $side_img4 = uploadEditImg('side_img4') ?? ($old_side4 !== '' ? $old_side4 : null);
        $side_img5 = uploadEditImg('side_img5') ?? ($old_side5 !== '' ? $old_side5 : null);

        $trackedOld = [
            'product_code'     => (string)($existing['product_code'] ?? ''),
            'name'             => (string)($existing['name'] ?? ''),
            'category_name'    => (string)($existing['category_name'] ?? ''),
            'purchase_price'   => (float)($existing['purchase_price'] ?? 0),
            'reseller_price'   => (float)($existing['reseller_price'] ?? 0),
            'sell_price'       => (float)($existing['sell_price'] ?? 0),
            'discount_percent' => (float)($existing['discount_percent'] ?? 0),
            'stock'            => (int)($existing['stock'] ?? 0),
            'size'             => (string)($existing['size'] ?? ''),
            'color'            => (string)($existing['color'] ?? ''),
            'collection_name'  => (string)($existing['collection_name'] ?? ''),
            'description'      => (string)($existing['description'] ?? ''),
            'main_img'         => (string)($existing['main_img'] ?? ''),
        ];

        $trackedNew = [
            'product_code'     => $product_code,
            'name'             => $name,
            'category_name'    => $category_name,
            'purchase_price'   => $purchase_price,
            'reseller_price'   => $reseller['amount'],
            'sell_price'       => $sell['amount'],
            'discount_percent' => $discount_percent,
            'stock'            => $stock,
            'size'             => $size,
            'color'            => $color,
            'collection_name'  => $collection_name,
            'description'      => $description,
            'main_img'         => (string)($main_img ?? ''),
        ];

        $diffOld = [];
        $diffNew = [];
        foreach ($trackedNew as $key => $newVal) {
            $oldVal = $trackedOld[$key];
            if ($oldVal !== $newVal) {
                $diffOld[$key] = $oldVal;
                $diffNew[$key] = $newVal;
            }
        }

        $pdo->beginTransaction();

        $sql = "UPDATE products SET
            product_code = ?, name = ?, category_name = ?, purchase_price = ?,
            reseller_markup_percent = ?, sell_markup_percent = ?, reseller_price = ?, sell_price = ?,
            discount_percent = ?, description = ?, size = ?, color = ?, stock = ?, collection_name = ?,
            main_img = ?, side_img1 = ?, side_img2 = ?, side_img3 = ?, side_img4 = ?, side_img5 = ?
            WHERE id = ?";

        $stmt = $pdo->prepare($sql);
        $stmt->execute([
            $product_code,
            $name,
            $category_name,
            $purchase_price,
            $reseller['percent'],
            $sell['percent'],
            $reseller['amount'],
            $sell['amount'],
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
            $product_id
        ]);

        if (!empty($diffNew)) {
            $logStmt = $pdo->prepare(
                "INSERT INTO product_log (product_id, admin_id, action, old, new) VALUES (?, ?, 'update', ?, ?)"
            );
            $logStmt->execute([
                $product_id,
                $current_user_id,
                json_encode($diffOld, JSON_UNESCAPED_UNICODE),
                json_encode($diffNew, JSON_UNESCAPED_UNICODE)
            ]);
        }

        $pdo->commit();

        $_SESSION['status'] = "Product Updated Successfully!";
        $_SESSION['status_type'] = "success";

        $response = ['status' => 'success', 'message' => 'Product Updated Successfully!'];
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $response = ['status' => 'error', 'message' => 'Database Error: ' . $e->getMessage()];
    }
}

echo json_encode($response);
exit;
