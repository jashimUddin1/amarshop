<?php
require_once 'config.php';
ensure_admin_account_data($pdo);

$login_csrf_token = csrf_token();
$error = is_string($_SESSION['admin_login_error'] ?? null) ? $_SESSION['admin_login_error'] : '';
unset($_SESSION['admin_login_error']);
$email = is_string($_SESSION['admin_login_email'] ?? null) ? $_SESSION['admin_login_email'] : '';
unset($_SESSION['admin_login_email']);
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Login - AmarShop Admin</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body class="bg-light">

    <div class="container min-vh-100 d-flex justify-content-center align-items-center">
        <div class="card shadow border-0 p-4 col-12 col-sm-8 col-md-6 col-lg-4">
            <div class="card-body">
                <h3 class="card-title text-center fw-bold mb-1">AmarShop</h3>
                <p class="text-center text-muted small mb-4">Sign in to your admin panel</p>

                <div id="loginError" class="alert alert-danger p-2 small text-center<?= $error === '' ? ' d-none' : ''; ?>" role="alert" aria-live="assertive"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8'); ?></div>

                <form id="adminLoginForm" action="login_core.php" method="POST">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($login_csrf_token, ENT_QUOTES, 'UTF-8'); ?>">
                    <div class="mb-3">
                        <label for="email" class="form-label text-secondary">Email Address</label>
                        <input
                            type="email"
                            class="form-control"
                            id="email"
                            name="email"
                            value="<?= htmlspecialchars($email, ENT_QUOTES, 'UTF-8'); ?>"
                            placeholder="name@example.com"
                            autocomplete="username"
                            required
                        >
                    </div>

                    <div class="mb-3">
                        <div class="d-flex justify-content-between align-items-center mb-1">
                            <label for="password" class="form-label text-secondary mb-0">Password</label>
                            <a href="#" class="text-decoration-none small">Forgot?</a>
                        </div>
                        <input
                            type="password"
                            class="form-control"
                            id="password"
                            name="password"
                            placeholder="Password"
                            autocomplete="current-password"
                            required
                        >
                    </div>

                    <div class="mb-3 form-check">
                        <input type="checkbox" class="form-check-input" id="remember" name="remember">
                        <label class="form-check-label text-secondary small" for="remember">Remember me</label>
                    </div>

                    <button id="loginSubmitButton" type="submit" class="btn btn-primary w-100 fw-semibold">Login</button>
                </form>

                <div class="text-center mt-4">
                    <p class="small text-muted mb-0">
                        Don't have an account? <a href="#" class="text-decoration-none fw-semibold">Sign Up</a>
                    </p>
                </div>
            </div>
        </div>
    </div>

    <script>
    const loginForm = document.getElementById('adminLoginForm');
    const loginError = document.getElementById('loginError');
    const loginSubmitButton = document.getElementById('loginSubmitButton');

    loginForm.addEventListener('submit', async function (event) {
        event.preventDefault();
        if (!loginForm.reportValidity()) return;

        loginError.textContent = '';
        loginError.classList.add('d-none');
        loginSubmitButton.disabled = true;
        loginSubmitButton.textContent = 'Signing in...';

        try {
            const response = await fetch(loginForm.action, {
                method: 'POST',
                headers: {
                    'Accept': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest'
                },
                body: new FormData(loginForm),
                credentials: 'same-origin'
            });
            const data = await response.json();

            if (response.ok && data.status === 'success' && typeof data.redirect_url === 'string') {
                window.location.assign(data.redirect_url);
                return;
            }

            loginError.textContent = data.message || 'Unable to log in. Please try again.';
            loginError.classList.remove('d-none');
        } catch (error) {
            console.error('Admin login request failed:', error);
            loginError.textContent = 'Unable to log in right now. Please try again.';
            loginError.classList.remove('d-none');
        } finally {
            loginSubmitButton.disabled = false;
            loginSubmitButton.textContent = 'Login';
        }
    });
    </script>
</body>
</html>
