<?php
declare(strict_types=1);

namespace App;

/**
 * 配置加载与校验。
 *
 * 优先级：config.local.php > 内置默认值。
 * Token 仅存在于服务端内存与配置文件，永远不会经过任何对外接口。
 */
final class Config
{
    private function __construct(private array $values)
    {
    }

    public static function defaults(): array
    {
        return [
            // GitHub Personal Access Token（仅服务端使用）
            'github_token' => '',

            // GitHub REST API 版本（X-GitHub-Api-Version）
            'github_api_version' => '2026-03-10',
            'github_api_base' => 'https://api.github.com',
            // 是否允许以 http:// 访问 API（默认仅 HTTPS；本地回环地址总是允许）
            'allow_insecure_api' => false,

            // 时区（页面展示使用；GitHub 时间统一按 UTC 存储）
            'timezone' => 'Asia/Taipei',

            // 每次分批处理多少个仓库
            'batch_size' => 10,

            // “最近半年”使用日历月
            'stale_months' => 6,

            // 超过半年的仓库，两次成功检查的最小间隔（秒）
            'old_repo_check_interval' => 86400,

            // HTTP
            'user_agent' => 'GitHubStarsReleaseMonitor/1.0',
            'timeout' => 20,
            'connect_timeout' => 10,
            'max_retries' => 2,

            // 存储目录（必须在 Web 根目录之外）
            'storage_dir' => APP_ROOT . '/storage',
            'log_dir' => APP_ROOT . '/logs',

            // 可选的页面访问保护（默认关闭，推荐生产环境用 Nginx Basic Auth）
            'auth' => [
                'enabled' => false,
                'username' => 'admin',
                // php -r "echo password_hash('your-password', PASSWORD_DEFAULT);"
                'password_hash' => '',
            ],
        ];
    }

    public static function load(?string $configFile = null): self
    {
        $file = $configFile ?? APP_ROOT . '/config.local.php';
        $values = [];

        if (is_file($file)) {
            /** @var mixed $loaded */
            $loaded = require $file;
            if (is_array($loaded)) {
                $values = $loaded;
            } else {
                throw new StorageException('config_files', '配置文件 config.local.php 必须返回 PHP 数组');
            }
        }

        return self::fromArray($values);
    }

    public static function fromArray(array $values): self
    {
        $defaults = self::defaults();

        $merged = $defaults;
        foreach ($values as $key => $value) {
            if ($key === 'auth' && is_array($value)) {
                $merged['auth'] = array_merge($defaults['auth'], $value);
                continue;
            }
            $merged[$key] = $value;
        }

        $merged['github_token'] = trim((string) $merged['github_token']);
        $merged['batch_size'] = max(1, min(50, (int) $merged['batch_size']));
        $merged['stale_months'] = max(1, min(60, (int) $merged['stale_months']));
        $merged['old_repo_check_interval'] = max(3600, (int) $merged['old_repo_check_interval']);
        $merged['max_retries'] = max(0, min(5, (int) $merged['max_retries']));
        $merged['timeout'] = max(5, min(120, (int) $merged['timeout']));
        $merged['connect_timeout'] = max(3, min(60, (int) $merged['connect_timeout']));
        $merged['github_api_base'] = rtrim((string) $merged['github_api_base'], '/');
        $merged['github_api_version'] = trim((string) $merged['github_api_version']);
        $merged['auth']['enabled'] = (bool) $merged['auth']['enabled'];

        $tz = (string) $merged['timezone'];
        if (!in_array($tz, \DateTimeZone::listIdentifiers(), true)) {
            $tz = 'UTC';
        }
        $merged['timezone'] = $tz;

        $config = new self($merged);
        $config->applyTimezone();

        return $config;
    }

    private function applyTimezone(): void
    {
        date_default_timezone_set((string) $this->values['timezone']);
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->values[$key] ?? $default;
    }

    public function token(): string
    {
        return (string) $this->values['github_token'];
    }

    public function hasToken(): bool
    {
        return $this->token() !== '';
    }

    public function batchSize(): int
    {
        return (int) $this->values['batch_size'];
    }

    public function staleMonths(): int
    {
        return (int) $this->values['stale_months'];
    }

    public function oldRepoInterval(): int
    {
        return (int) $this->values['old_repo_check_interval'];
    }

    public function storageDir(): string
    {
        return (string) $this->values['storage_dir'];
    }

    public function logDir(): string
    {
        return (string) $this->values['log_dir'];
    }

    public function authEnabled(): bool
    {
        return (bool) ($this->values['auth']['enabled'] ?? false);
    }

    public function authConfig(): array
    {
        return (array) $this->values['auth'];
    }

    /** 可以安全暴露给浏览器的配置项（不含任何密钥）。 */
    public function publicInfo(): array
    {
        return [
            'has_token' => $this->hasToken(),
            'github_api_version' => (string) $this->values['github_api_version'],
            'timezone' => (string) $this->values['timezone'],
            'batch_size' => $this->batchSize(),
            'stale_months' => $this->staleMonths(),
            'old_repo_check_interval' => $this->oldRepoInterval(),
            'auth_enabled' => $this->authEnabled(),
        ];
    }

    public function all(): array
    {
        return $this->values;
    }
}
