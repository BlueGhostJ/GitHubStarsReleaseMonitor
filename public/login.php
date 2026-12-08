<?php
declare(strict_types=1);

use App\App;
use App\Security;
use App\Support;

require_once __DIR__ . '/../app/bootstrap.php';

Security::boot();

$app = App::get();
$error = '';

if (!$app->config->authEnabled()) {
    header('Location: index.php', true, 302);
    exit;
}

if (Security::isAuthenticated($app->config)) {
    header('Location: index.php', true, 302);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $token = isset($_POST['csrf_token']) ? (string) $_POST['csrf_token'] : '';
    $expected = $_SESSION['csrf_token'] ?? '';

    if (!is_string($expected) || $expected === '' || !hash_equals($expected, $token)) {
        $error = '会话已过期，请重新提交。';
    } else {
        $username = isset($_POST['username']) ? (string) $_POST['username'] : '';
        $password = isset($_POST['password']) ? (string) $_POST['password'] : '';

        if (Security::login($app->config, $username, $password)) {
            header('Location: index.php', true, 302);
            exit;
        }
        $error = '用户名或密码错误。';
        usleep(400000);
    }
}
?>
<!doctype html>
<html lang="zh-CN">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>登录 · GitHub Star Release Monitor</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="assets/css/style.css" rel="stylesheet">
</head>
<body class="login-page">
<div class="login-card">
    <div class="brand mb-4">
        <div class="brand-mark" aria-hidden="true">★</div>
        <div>
            <h1 class="brand-title">GitHub Star Release Monitor</h1>
            <p class="brand-sub">请登录后访问</p>
        </div>
    </div>

    <?php if ($error !== ''): ?>
        <div class="alert alert-danger py-2"><?= Support::h($error) ?></div>
    <?php endif; ?>

    <form method="post" autocomplete="off">
        <input type="hidden" name="csrf_token" value="<?= Support::h(Security::csrfToken()) ?>">
        <div class="mb-3">
            <label class="form-label" for="username">用户名</label>
            <input class="form-control" id="username" name="username" required autofocus>
        </div>
        <div class="mb-4">
            <label class="form-label" for="password">密码</label>
            <input class="form-control" id="password" name="password" type="password" required>
        </div>
        <button class="btn btn-primary w-100" type="submit">登录</button>
    </form>
</div>
</body>
</html>
