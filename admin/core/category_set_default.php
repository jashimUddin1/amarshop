<?php
header('Content-Type: application/json');

require_once '../auth/config.php';
require_admin();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['status' => 'error', 'message' => 'Invalid request method.']);
    exit;
}

$id = isset($_POST['id']) ? (int)$_POST['id'] : 0;
if ($id <= 0) {
    echo json_encode(['status' => 'error', 'message' => 'Invalid category ID.']);
    exit;
}

try {
    $stmt = $pdo->prepare("SELECT id, name, is_default FROM categories WHERE id = ?");
    $stmt->execute([$id]);
    $cat = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$cat) {
        echo json_encode(['status' => 'error', 'message' => 'Category not found.']);
        exit;
    }

    $currentlyDefault = (int)($cat['is_default'] ?? 0) === 1;

    $pdo->beginTransaction();
    $pdo->exec("UPDATE categories SET is_default = 0");

    if (!$currentlyDefault) {
        $upd = $pdo->prepare("UPDATE categories SET is_default = 1 WHERE id = ?");
        $upd->execute([$id]);
        $_SESSION['success'] = '"' . $cat['name'] . '" set as default category for Products.';
    } else {
        $_SESSION['success'] = 'Default category cleared. Products will show All categories.';
    }
    $pdo->commit();

    echo json_encode(['status' => 'success']);
} catch (PDOException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    echo json_encode(['status' => 'error', 'message' => 'Database error: ' . $e->getMessage()]);
}