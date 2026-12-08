<?php
declare(strict_types=1);

namespace App;

/**
 * 会话 / CSRF / 访问保护。
 *
 * - 所有 POST 接口都必须通过 CSRF 校验（X-CSRF-Token 头）。
 * - 可选的密码保护（config.local.php 中 auth.enabled = true），
 *   生产环境也可以只用 Nginx Basic Auth。
 */
final class Security
{
    private const SESSION_NAME = 'gsrm_session';
    private const AUTH_TTL = 43200; // 12 小时

    public static function boot(): void
    {
        if (PHP_SAPI !== 'cli' && session_status() !== PHP_SESSION_ACTIVE) {
            $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
                || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');

            session_name(self::SESSION_NAME);
            session_set_cookie_params([
                'lifetime' => 0,
                'path' => '/',
                'httponly' => true,
                'secure' => $secure,
                'samesite' => 'Lax',
            ]);
            @session_start();
        }

        if (PHP_SAPI !== 'cli') {
            header('X-Frame-Options: SAMEORIGIN');
            header('X-Content-Type-Options: nosniff');
            header('Referrer-Policy: no-referrer');
            header('X-XSS-Protection: 0');
        }
    }

    public static function csrfToken(): string
    {
        if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['csrf_token'];
    }

    /** 校验 CSRF（请求头优先，兼容表单字段）。失败抛 SecurityException。 */
    public static function validateCsrf(): void
    {
        $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
        if (!is_string($token) || $token === '') {
            $token = isset($_POST['csrf_token']) && is_string($_POST['csrf_token']) ? $_POST['csrf_token'] : '';
        }

        $expected = $_SESSION['csrf_token'] ?? '';
        if (!is_string($expected) || $expected === '' || !hash_equals($expected, $token)) {
            throw new SecurityException('csrf', 'CSRF 校验失败，请刷新页面后重试');
        }
    }

    public static function isAuthenticated(Config $config): bool
    {
        if (!$config->authEnabled()) {
            return true;
        }

        $authAt = $_SESSION['auth_at'] ?? null;
        if (!is_int($authAt) || (time() - $authAt) > self::AUTH_TTL) {
            return false;
        }

        return (bool) ($_SESSION['authenticated'] ?? false);
    }

    public static function login(Config $config, string $username, string $password): bool
    {
        if (!$config->authEnabled()) {
            return true;
        }

        $auth = $config->authConfig();
        $expectedUser = (string) ($auth['username'] ?? 'admin');
        $hash = (string) ($auth['password_hash'] ?? '');

        if ($hash === '' || !password_verify($password, $hash) || !hash_equals($expectedUser, $username)) {
            return false;
        }

        session_regenerate_id(true);
        $_SESSION['authenticated'] = true;
        $_SESSION['auth_at'] = time();
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));

        return true;
    }

    public static function logout(): void
    {
        $_SESSION = [];
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
    }

    /**
     * 页面保护：未登录则跳转登录页。
     * 返回 true 表示可以继续渲染页面。
     */
    public static function requirePage(Config $config): bool
    {
        if (self::isAuthenticated($config)) {
            return true;
        }

        if (PHP_SAPI !== 'cli') {
            header('Location: login.php', true, 302);
        }
        return false;
    }

    public static function requireAuthApi(Config $config): void
    {
        if (!self::isAuthenticated($config)) {
            throw new SecurityException('auth_required', '未登录或登录已过期');
        }
    }
}
