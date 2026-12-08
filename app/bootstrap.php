<?php
declare(strict_types=1);

/**
 * 应用引导文件：定义根目录、加载类文件、统一错误处理。
 * 不依赖 Composer / autoload 扩展。
 */

if (!defined('APP_ROOT')) {
    define('APP_ROOT', dirname(__DIR__));
}

// 输出缓冲：即使某个文件带有 BOM 或意外空白输出，也不会导致响应头失效
if (PHP_SAPI !== 'cli' && !ob_get_level()) {
    ob_start();
}

// mbstring 不是必需扩展，提供基于 PCRE 的兜底实现（仅在扩展缺失时定义）
if (!extension_loaded('mbstring')) {
    // @codingStandardsIgnoreStart
    function mb_strlen(string $string, ?string $encoding = null): int
    {
        $count = preg_match_all('/./us', $string);
        return $count === false ? strlen($string) : (int) $count;
    }

    function mb_substr(string $string, int $start, ?int $length = null, ?string $encoding = null): string
    {
        $chars = preg_split('//u', $string, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $slice = $length === null ? array_slice($chars, $start) : array_slice($chars, $start, $length);
        return implode('', $slice);
    }
    // @codingStandardsIgnoreEnd
}

require_once APP_ROOT . '/app/Support.php';
require_once APP_ROOT . '/app/Exceptions.php';
require_once APP_ROOT . '/app/Config.php';
require_once APP_ROOT . '/app/Logger.php';
require_once APP_ROOT . '/app/JsonStorage.php';
require_once APP_ROOT . '/app/GitHubClient.php';
require_once APP_ROOT . '/app/ReleaseChecker.php';
require_once APP_ROOT . '/app/RepositoryManager.php';
require_once APP_ROOT . '/app/RefreshManager.php';
require_once APP_ROOT . '/app/Security.php';
require_once APP_ROOT . '/app/Api.php';
require_once APP_ROOT . '/app/App.php';

if (PHP_SAPI !== 'cli') {
    // 不向浏览器暴露堆栈；错误写入日志
    set_exception_handler(static function (\Throwable $e): void {
        error_log('[gsrm] ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());

        if (!headers_sent()) {
            http_response_code(500);
            header('Content-Type: text/plain; charset=utf-8');
        }
        echo "服务器内部错误，请查看 logs/sync.log\n";
    });
}

date_default_timezone_set('UTC');
