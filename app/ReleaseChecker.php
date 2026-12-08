<?php
declare(strict_types=1);

namespace App;

/**
 * 单个仓库的 Release 检查（含 ETag 条件请求）。
 *
 * 输出 $outcome 的关键字段：
 *  - outcome:       updated | unchanged | no_release | error | auth_error | rate_limited | forbidden
 *  - release_action: set | clear | keep_checked | keep
 *      set          更新 Release 数据（HTTP 200 且带正式 Release）
 *      clear        确认没有正式 Release（公开仓库 404）
 *      keep_checked 数据未变化但检查成功（HTTP 304），更新 last_checked_at
 *      keep         检查失败，保留旧 Release 数据，不更新 last_checked_at
 *  - abort:         是否需要中断整批任务（认证错误 / 限流）
 */
final class ReleaseChecker
{
    public function __construct(private GitHubClient $client)
    {
    }

    /**
     * @param array $repo repos.json 中的单条记录
     * @return array{
     *   outcome:string,release_action:string,release:?array,etag:?string,http_status:int,
     *   error:?string,abort:bool,retry_after:?int,new_release:bool,rate:array,message:string
     * }
     */
    public function check(array $repo): array
    {
        $fullName = (string) ($repo['full_name'] ?? '');
        if ($fullName === '' || !Support::isValidRepoName($fullName)) {
            return $this->outcome('error', 'keep', [], [
                'http_status' => 0,
                'error' => '仓库名称非法',
                'message' => '仓库名称非法',
            ]);
        }

        $etag = isset($repo['etag']) && is_string($repo['etag']) ? $repo['etag'] : null;

        try {
            $response = $this->client->getLatestRelease($fullName, $etag);
        } catch (\Throwable $e) {
            $kind = $e instanceof AppException ? $e->kind() : 'network_error';
            $outcome = in_array($kind, ['auth_error', 'rate_limited'], true) ? $kind : 'error';
            return $this->outcome($outcome, 'keep', [], [
                'http_status' => $e instanceof AppException ? $e->httpStatus() : 0,
                'error' => $e->getMessage(),
                'message' => $e->getMessage(),
                'abort' => in_array($kind, ['auth_error', 'rate_limited'], true),
                'retry_after' => $e instanceof AppException ? $e->retryAfter() : null,
            ]);
        }

        $status = (int) $response['status'];
        $headers = $response['headers'] ?? [];
        $rate = $response['rate'] ?? [];

        if ($status === 0) {
            return $this->outcome('error', 'keep', [], [
                'http_status' => 0,
                'error' => '网络错误：' . ($response['error'] ?? '无法连接 GitHub API'),
                'message' => '网络错误，已保留上次数据',
                'rate' => $rate,
            ]);
        }

        // 304 Not Modified：不重新下载，只更新检查时间
        if ($status === 304) {
            return $this->outcome('unchanged', 'keep_checked', [], [
                'http_status' => 304,
                'etag' => isset($headers['etag']) ? (string) $headers['etag'] : null,
                'message' => 'Release 未变化（HTTP 304）',
                'rate' => $rate,
            ]);
        }

        if ($status >= 200 && $status < 300) {
            $data = $response['json'];
            if (!is_array($data) || !isset($data['id'])) {
                return $this->outcome('error', 'keep', [], [
                    'http_status' => $status,
                    'error' => 'Release 响应格式异常',
                    'message' => 'Release 响应格式异常，已保留上次数据',
                    'rate' => $rate,
                ]);
            }

            $release = $this->normalize($data);
            if ($release['draft'] || $release['prerelease']) {
                // /releases/latest 正常不会返回，防御性处理
                return $this->outcome('error', 'keep', [], [
                    'http_status' => $status,
                    'error' => 'GitHub 返回了非正式 Release',
                    'message' => '返回的 Release 非正式版本，已保留上次数据',
                    'rate' => $rate,
                ]);
            }

            $oldId = $repo['release']['id'] ?? null;
            $newRelease = $oldId === null || (int) $oldId !== (int) $release['id'];

            return $this->outcome('updated', 'set', $release, [
                'http_status' => $status,
                'etag' => isset($headers['etag']) ? (string) $headers['etag'] : null,
                'new_release' => $newRelease,
                'message' => $newRelease ? '发现新 Release：' . $release['tag_name'] : 'Release 已更新',
                'rate' => $rate,
            ]);
        }

        if ($status === 404) {
            $isPrivate = (bool) ($repo['private'] ?? false);
            if ($isPrivate) {
                // 私有仓库 404 无法区分“没有 Release”与“无权访问”
                return $this->outcome('forbidden', 'keep', [], [
                    'http_status' => 404,
                    'error' => '私有仓库返回 404：可能没有正式 Release，也可能 Token 无权访问该仓库（请确认 Contents: Read-only 权限）',
                    'message' => '私有仓库 404，无法确认状态，已保留上次数据',
                    'rate' => $rate,
                ]);
            }

            return $this->outcome('no_release', 'clear', [], [
                'http_status' => 404,
                'etag' => null,
                'message' => '该仓库暂无正式 Release',
                'rate' => $rate,
            ]);
        }

        if ($status === 401) {
            return $this->outcome('auth_error', 'keep', [], [
                'http_status' => 401,
                'error' => 'Token 无效或已过期（HTTP 401）',
                'message' => 'Token 无效或已过期',
                'abort' => true,
                'rate' => $rate,
            ]);
        }

        if ($this->client->isRateLimited($status, $headers, (string) $response['body'])) {
            $retryAfter = $this->retryAfter($headers);
            return $this->outcome('rate_limited', 'keep', [], [
                'http_status' => $status,
                'error' => 'GitHub API 触发限流（HTTP ' . $status . '）',
                'message' => 'GitHub API 限流，任务已暂停',
                'abort' => true,
                'retry_after' => $retryAfter,
                'rate' => $rate,
            ]);
        }

        if ($status === 403) {
            return $this->outcome('forbidden', 'keep', [], [
                'http_status' => 403,
                'error' => '无权访问该仓库（HTTP 403）',
                'message' => '无权访问该仓库，已保留上次数据',
                'rate' => $rate,
            ]);
        }

        return $this->outcome('error', 'keep', [], [
            'http_status' => $status,
            'error' => 'GitHub 返回异常状态 HTTP ' . $status,
            'message' => '检查失败（HTTP ' . $status . '），已保留上次数据',
            'rate' => $rate,
        ]);
    }

    /**
     * 只保留规范要求的字段，避免把 GitHub 的冗余数据写入磁盘。
     */
    private function normalize(array $data): array
    {
        return [
            'id' => (int) ($data['id'] ?? 0),
            'tag_name' => (string) ($data['tag_name'] ?? ''),
            'name' => (string) ($data['name'] ?? ''),
            'body' => (string) ($data['body'] ?? ''),
            'published_at' => isset($data['published_at']) ? (string) $data['published_at'] : null,
            'created_at' => isset($data['created_at']) ? (string) $data['created_at'] : null,
            'html_url' => (string) ($data['html_url'] ?? ''),
            'draft' => (bool) ($data['draft'] ?? false),
            'prerelease' => (bool) ($data['prerelease'] ?? false),
        ];
    }

    private function retryAfter(array $headers): int
    {
        if (isset($headers['retry-after']) && is_numeric($headers['retry-after'])) {
            return max(0, (int) $headers['retry-after']);
        }
        if (isset($headers['x-ratelimit-reset']) && is_numeric($headers['x-ratelimit-reset'])) {
            return max(5, (int) $headers['x-ratelimit-reset'] - time());
        }
        return 60;
    }

    private function outcome(string $outcome, string $action, ?array $release, array $extra): array
    {
        return array_merge([
            'outcome' => $outcome,
            'release_action' => $action,
            'release' => $release,
            'etag' => null,
            'http_status' => 0,
            'error' => null,
            'abort' => false,
            'retry_after' => null,
            'new_release' => false,
            'rate' => [],
            'message' => '',
        ], $extra);
    }
}
