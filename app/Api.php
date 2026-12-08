<?php
declare(strict_types=1);

namespace App;

/**
 * JSON 接口统一出口。
 *
 * 统一响应格式：
 *   成功：{"ok":true,"data":{...}}
 *   失败：{"ok":false,"error":"...","code":"..."}
 */
final class Api
{
    private const KIND_HTTP = [
        'invalid_input' => 400,
        'not_found' => 404,
        'csrf' => 403,
        'auth_required' => 401,
        'auth_error' => 502,
        'forbidden' => 502,
        'rate_limited' => 429,
        'network_error' => 502,
        'server_error' => 502,
        'storage_error' => 500,
        'config_files' => 500,
        'config_error' => 500,
    ];

    public static function json(array $payload, int $httpStatus = 200): void
    {
        // 丢弃此前可能产生的任何输出（BOM、空白、警告），确保响应头与 JSON 干净
        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        if (!headers_sent()) {
            http_response_code($httpStatus);
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store, no-cache, must-revalidate');
            header('X-Content-Type-Options: nosniff');
        }

        echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
        if (PHP_SAPI !== 'cli') {
            exit;
        }
    }

    public static function ok(mixed $data): void
    {
        self::json(['ok' => true, 'data' => $data]);
    }

    public static function fail(string $message, int $httpStatus = 400, string $code = 'error', array $extra = []): void
    {
        self::json(array_merge(['ok' => false, 'error' => $message, 'code' => $code], $extra), $httpStatus);
    }

    /**
     * 统一异常处理外壳。
     *
     * @param callable(App):mixed $handler
     */
    public static function handle(callable $handler, bool $requireAuth = true): void
    {
        $app = null;
        try {
            $app = App::get();
            if ($requireAuth) {
                Security::requireAuthApi($app->config);
            }

            $data = $handler($app);
            self::ok($data);
        } catch (AppException $e) {
            $status = $e->httpStatus() > 0
                ? $e->httpStatus()
                : (self::KIND_HTTP[$e->kind()] ?? 500);

            if (!in_array($e->kind(), ['invalid_input', 'not_found', 'csrf', 'auth_required'], true)) {
                $app?->log->error('接口错误', ['kind' => $e->kind(), 'message' => $e->getMessage()]);
            }

            $extra = [];
            if ($e->retryAfter() !== null) {
                $extra['retry_after'] = $e->retryAfter();
            }

            self::fail($e->getMessage(), $status, $e->kind(), $extra);
        } catch (\Throwable $e) {
            $app?->log->error('未处理异常', [
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);
            self::fail('服务器内部错误（详情见 logs/sync.log）', 500, 'internal_error');
        }
    }

    /** 读取 JSON 请求体（POST）。 */
    public static function input(): array
    {
        $raw = file_get_contents('php://input');
        if (!is_string($raw) || trim($raw) === '') {
            return $_POST;
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : $_POST;
    }

    /** 要求请求方法，否则 405。 */
    public static function requireMethod(string $method): void
    {
        $actual = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        if ($actual !== strtoupper($method)) {
            throw new AppException('invalid_input', '仅支持 ' . strtoupper($method) . ' 请求', 405);
        }
    }

    /**
     * 请求守卫：方法 + CSRF。
     * 必须在 Api::handle() 的闭包内部调用，这样异常才会被统一转换成 JSON 错误响应。
     */
    public static function guard(string $method, bool $csrf = false): void
    {
        self::requireMethod($method);
        if ($csrf) {
            Security::validateCsrf();
        }
    }
}
