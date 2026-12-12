<?php
require_once 'config.php';

function respond_to_admin_login(string $status, string $message, int $http_status, ?string $redirect_url = null): void
{
    $is_ajax = ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest'
        || strpos($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json') !== false;

    if ($is_ajax) {
        http_response_code($http_status);
        header('Content-Type: application/json; charset=utf-8');
        $response = ['status' => $status, 'message' => $message];
        if ($redirect_url !== null) {
            $response['redirect_url'] = $redirect_url;
        }
        echo json_encode($response);
        exit;
    }

    if ($status === 'success' && $redirect_url !== null) {
        header('Location: ' . $redirect_url);
        exit;
    }

    $_SESSION['admin_login_error'] = $message;
    $_SESSION['admin_login_email'] = is_string($_POST['email'] ?? null) ? trim($_POST['email']) : '';
    header('Location: ' . base_url('auth/login.php'));
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    respond_to_admin_login('error', 'Method not allowed.', 405);
}

$submitted_csrf = is_string($_POST['csrf_token'] ?? null) ? $_POST['csrf_token'] : '';
$expected_csrf = is_string($_SESSION['csrf_token'] ?? null) ? $_SESSION['csrf_token'] : '';
if ($expected_csrf === '' || !hash_equals($expected_csrf, $submitted_csrf)) {
    respond_to_admin_login('error', 'Your session expired. Reload the page and try again.', 400);
}

ensure_admin_account_data($pdo);

$email_input = $_POST['email'] ?? '';
$password_input = $_POST['password'] ?? '';
$email = is_string($email_input) ? trim($email_input) : '';
$password = is_string($password_input) ? $password_input : '';

if ($email === '' || $password === '') {
    respond_to_admin_login('error', 'Please fill in all fields.', 400);
}

try {
    $stmt = $pdo->prepare('
        SELECT id, admin_name, email, password, role
        FROM admin_users
        WHERE email = :email
        LIMIT 1
    ');
    $stmt->execute([':email' => $email]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$user || !password_verify($password, (string)$user['password']) ||
        !in_array(strtoupper(trim((string)$user['role'])), admin_staff_roles(), true)) {
        respond_to_admin_login('error', 'Invalid email or password.', 401);
    }

    session_regenerate_id(true);
    $_SESSION['user_id'] = (int)$user['id'];
    $_SESSION['admin_user_id'] = (int)$user['id'];
    $_SESSION['email'] = (string)$user['email'];
    $_SESSION['user_name'] = (string)($user['admin_name'] ?: $user['email']);
    $role = strtoupper(trim((string)$user['role']));
    $_SESSION['user_role'] = $role;
    $allowed_tabs = admin_effective_tab_keys($pdo, (int)$user['id'], $role);
    $redirect_url = base_url(admin_landing_page($allowed_tabs));

    respond_to_admin_login('success', 'Login successful.', 200, $redirect_url);
} catch (PDOException $e) {
    error_log('Admin login failed: ' . $e->getMessage());
    respond_to_admin_login('error', 'Unable to log in right now. Please try again.', 500);
}
