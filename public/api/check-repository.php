<?php
declare(strict_types=1);

use App\Api;
use App\App;
use App\Support;

require_once __DIR__ . '/_common.php';

Api::handle(function (App $app): array {
    Api::guard('POST', true);

    $input = Api::input();
    $repo = isset($input['repo']) && is_string($input['repo']) ? trim($input['repo']) : '';

    // 只允许操作当前 Star 列表中的仓库，杜绝任意 URL / 任意仓库请求
    if (!Support::isValidRepoName($repo)) {
        throw new \App\AppException('invalid_input', '仓库名称格式非法');
    }

    if (!$app->config->hasToken()) {
        throw new \App\AppException('config_error', '尚未配置 GitHub Token，请编辑 config.local.php 后重试');
    }

    $result = $app->repos->checkOne($repo);
    $outcome = $result['outcome'];

    $messages = [
        'updated' => '检查完成：' . ($outcome['new_release'] ? '发现新 Release ' : 'Release 已同步 ') . (string) ($outcome['release']['tag_name'] ?? ''),
        'unchanged' => '检查完成：Release 未变化（ETag 命中 304）',
        'no_release' => '检查完成：该仓库暂无正式 Release',
        'forbidden' => '检查异常：' . (string) $outcome['error'],
        'rate_limited' => 'GitHub API 限流，请稍后重试',
        'auth_error' => 'Token 无效或已过期，请更新 config.local.php',
        'error' => '检查失败：' . (string) $outcome['error'],
    ];

    $stats = $app->repos->stats();

    return [
        'repo' => $repo,
        'outcome' => $outcome['outcome'],
        'new_release' => (bool) $outcome['new_release'],
        'release' => $result['presented'],
        'last_checked_at' => $result['record']['last_checked_at'] ?? null,
        'last_attempt_at' => $result['record']['last_attempt_at'] ?? null,
        'check_status' => $result['record']['check_status'] ?? 'unknown',
        'last_error' => $result['record']['last_error'] ?? null,
        'http_status' => (int) $outcome['http_status'],
        'message' => $messages[$outcome['outcome']] ?? (string) $outcome['message'],
        'stats' => [
            'total_stars' => $stats['total_stars'],
            'with_release' => $stats['with_release'],
            'without_release' => $stats['without_release'],
            'latest_published_at' => $stats['latest_published_at'],
        ],
    ];
});
