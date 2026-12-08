<?php
declare(strict_types=1);

/**
 * 配置示例。复制为 config.local.php 后填写自己的 GitHub Token。
 *
 * 注意：
 *  - config.local.php 必须放在 Web 根目录（public/）之外，禁止通过 HTTP 访问。
 *  - Token 只在本文件、且只在服务端使用，前端与 AJAX 响应中永远不会出现。
 *  - 修改配置后立即生效，无需重启 PHP-FPM（除非启用了 OPcache 且关闭了时间戳校验）。
 */

return [
    // ===== GitHub 认证 =====
    // Fine-grained PAT 需要：
    //   User permissions      -> Starring: Read-only
    //   Repository permissions-> Contents: Read-only（私有仓库还需要该仓库的访问授权）
    'github_token' => 'ghp_xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx',

    // GitHub REST API 版本（请求头 X-GitHub-Api-Version）
    'github_api_version' => '2026-03-10',

    // API 基地址（一般无需修改，仅 GitHub Enterprise 需要）
    'github_api_base' => 'https://api.github.com',

    // 是否允许用 http:// 访问 API（默认只允许 HTTPS；
    // 127.0.0.1 / localhost 始终允许，便于本地联调）
    'allow_insecure_api' => false,

    // ===== 时间与检查策略 =====
    'timezone' => 'Asia/Taipei',

    // 每次分批检查的仓库数量（建议 5~20）
    'batch_size' => 10,

    // “最近半年”使用日历月（6 = 六个日历月）
    'stale_months' => 6,

    // 超过半年没有新 Release 的仓库，两次成功检查的最小间隔（秒）
    // 86400 = 24 小时。同时用于“确认没有 Release”的仓库。
    'old_repo_check_interval' => 86400,

    // ===== HTTP =====
    'user_agent' => 'GitHubStarsReleaseMonitor/1.0',
    'timeout' => 20,
    'connect_timeout' => 10,
    // 网络错误 / 5xx 的最大重试次数（指数退避，0 表示不重试）
    'max_retries' => 2,

    // ===== 存储（必须位于 public/ 之外） =====
    'storage_dir' => __DIR__ . '/storage',
    'log_dir' => __DIR__ . '/logs',

    // ===== 可选：页面访问保护 =====
    // 生成密码哈希：
    //   php -r "echo password_hash('你的密码', PASSWORD_DEFAULT), PHP_EOL;"
    // 生产环境更推荐 Nginx Basic Auth（见 deploy/nginx.conf.example）
    'auth' => [
        'enabled' => false,
        'username' => 'admin',
        'password_hash' => '',
    ],
];
