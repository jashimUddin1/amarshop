<?php
require_once '../auth/config.php';
require_once __DIR__ . '/../../core/category_collections.php';
require_admin();
ensure_category_collection_column($pdo);
header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $category_name = trim($_POST['category_name'] ?? '');
    $sub_category  = trim($_POST['sub_category'] ?? '');
    $collection_slug = trim((string)($_POST['collection_slug'] ?? ''));

    if (empty($category_name)) {
        echo json_encode(['status' => 'error', 'message' => 'Category name is required.']);
        exit();
    }

    try {
        if ($collection_slug !== '') {
            $collection_check = $pdo->prepare('SELECT COUNT(*) FROM collections WHERE slug = :slug');
            $collection_check->execute([':slug' => $collection_slug]);
            if ((int)$collection_check->fetchColumn() !== 1) {
                echo json_encode(['status' => 'error', 'message' => 'Choose a valid collection.']);
                exit();
            }
        }
        // ১. ক্যাটাগরি অলরেডি আছে কিনা চেক করা
        $checkStmt = $pdo->prepare("SELECT id FROM categories WHERE LOWER(name) = LOWER(:name)");
        $checkStmt->execute([':name' => $category_name]);

        if ($checkStmt->rowCount() > 0) {
            echo json_encode(['status' => 'error', 'message' => 'Category name already exists!']);
            exit();
        }

        // ২. ছবি আপলোড প্রসেস করা; ছবি না দিলে default avatar ব্যবহার করা
        $upload_dir = '../../uploads/categories/';
        $default_photo = 'default-avatar.svg';
        if (!is_dir($upload_dir) && !mkdir($upload_dir, 0777, true) && !is_dir($upload_dir)) {
            echo json_encode(['status' => 'error', 'message' => 'Could not create the category image folder.']);
            exit();
        }
        if (!is_file($upload_dir . $default_photo)) {
            echo json_encode(['status' => 'error', 'message' => 'The default category avatar is missing.']);
            exit();
        }

        $photo_name = $default_photo;
        if (isset($_FILES['category_photo']) && $_FILES['category_photo']['error'] !== UPLOAD_ERR_NO_FILE) {
            if ($_FILES['category_photo']['error'] !== UPLOAD_ERR_OK) {
                echo json_encode(['status' => 'error', 'message' => 'Category photo upload failed.']);
                exit();
            }
            $file_ext = strtolower(pathinfo($_FILES['category_photo']['name'], PATHINFO_EXTENSION));
            $allowed_ext = ['jpg', 'jpeg', 'png', 'webp', 'gif'];
            $image_info = @getimagesize($_FILES['category_photo']['tmp_name']);
            if ((int)$_FILES['category_photo']['size'] > 5 * 1024 * 1024 ||
                !is_array($image_info) ||
                !in_array($image_info['mime'] ?? '', ['image/jpeg', 'image/png', 'image/webp', 'image/gif'], true)) {
                echo json_encode(['status' => 'error', 'message' => 'Invalid or oversized image.']);
                exit();
            }

            if (!in_array($file_ext, $allowed_ext)) {
                echo json_encode(['status' => 'error', 'message' => 'Invalid image format! Only JPG, JPEG, PNG, WEBP & GIF are allowed.']);
                exit();
            }

            $photo_name = 'cat_' . time() . '_' . rand(1000, 9999) . '.' . $file_ext;
            $target_path = $upload_dir . $photo_name;

            if (!move_uploaded_file($_FILES['category_photo']['tmp_name'], $target_path)) {
                echo json_encode(['status' => 'error', 'message' => 'Failed to upload category photo.']);
                exit();
            }
        }

        $pdo->beginTransaction();
        $stmt = $pdo->prepare("INSERT INTO categories (name, sub_category, category_photo, collection_slug) VALUES (:name, :sub_category, :photo, :collection_slug)");
        $stmt->execute([
            ':name'         => $category_name,
            ':sub_category'  => $sub_category,
            ':photo'        => $photo_name,
            ':collection_slug' => $collection_slug,
        ]);
        $update_products = $pdo->prepare("
            UPDATE products
            SET collection_name = :collection_slug
            WHERE LOWER(TRIM(category_name)) = LOWER(TRIM(:category_name))
        ");
        $update_products->execute([
            ':collection_slug' => $collection_slug,
            ':category_name' => $category_name,
        ]);
        $pdo->commit();

        $_SESSION['success'] = "Category added successfully!";
        echo json_encode(['status' => 'success', 'message' => 'Category added successfully!']);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        echo json_encode(['status' => 'error', 'message' => 'Database Error: ' . $e->getMessage()]);
    }
}