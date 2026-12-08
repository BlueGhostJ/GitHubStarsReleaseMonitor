<?php
declare(strict_types=1);

/**
 * 部署健康检查（不返回任何敏感信息，可用于监控探针）。
 *
 *   GET /ping.php        -> "pong"
 *   GET /ping.php?full=1 -> JSON 详情
 */

require_once __DIR__ . '/../app/bootstrap.php';

use App\App;

if (!isset($_GET['full'])) {
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store');
    echo 'pong';
    exit;
}

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$checks = [
    'php_version' => PHP_VERSION,
    'curl' => function_exists('curl_init'),
    'json' => function_exists('json_encode'),
    'storage_writable' => false,
    'logs_writable' => false,
    'token_configured' => false,
    'data_files' => [],
];

try {
    $app = App::get();
    $checks['storage_writable'] = is_writable($app->storage->dir());
    $checks['logs_writable'] = is_writable($app->config->logDir()) || is_writable(dirname($app->config->logDir()));
    $checks['token_configured'] = $app->config->hasToken();

    foreach (['repos', 'sync'] as $name) {
        $path = $app->storage->path($name);
        $checks['data_files'][$name] = is_file($path) ? filesize($path) : null;
    }
} catch (\Throwable $e) {
    $checks['error'] = $e->getMessage();
}

$ok = $checks['curl'] && $checks['json'] && $checks['storage_writable'] && !isset($checks['error']);

http_response_code($ok ? 200 : 500);
echo json_encode(['ok' => $ok, 'checks' => $checks], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
