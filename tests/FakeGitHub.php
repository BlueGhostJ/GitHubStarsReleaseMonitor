<?php
declare(strict_types=1);

/**
 * 测试用的假 GitHub API（注入到 GitHubClient 的 transport）。
 * 不发起任何真实网络请求。
 */
final class FakeGitHub
{
    /** @var array<int,array> Star 仓库（模拟 /user/starred 的 repo 对象） */
    public array $starred = [];

    /** @var array<string,array> 每个仓库的 Release 场景 */
    public array $releases = [];

    /** @var array<int,array{path:string,query:array,headers:string[]}> */
    public array $calls = [];

    public int $rateRemaining = 5000;
    public int $rateLimit = 5000;
    public ?int $rateReset = null;

    /** 强制网络错误（用于模拟超时） */
    public bool $networkFailure = false;

    /** 强制 Star 列表接口失败 */
    public ?array $starredFailure = null;

    public function addStarred(string $fullName, bool $private = false, int $id = 0): void
    {
        $this->starred[] = [
            'id' => $id > 0 ? $id : crc32($fullName),
            'full_name' => $fullName,
            'html_url' => 'https://github.com/' . $fullName,
            'private' => $private,
            'description' => 'test repository ' . $fullName,
            'stargazers_count' => 100,
        ];
    }

    /**
     * @param array $release 规范化 Release 数据
     */
    public function setRelease(string $fullName, array $release, ?string $etag = null): void
    {
        $this->releases[$fullName] = [
            'status' => 200,
            'release' => $release,
            'etag' => $etag,
        ];
    }

    public function setScenario(string $fullName, int|string $status, array $extra = []): void
    {
        $this->releases[$fullName] = array_merge([
            'status' => (int) $status,
        ], $extra);
    }

    public function releaseCalls(): array
    {
        return array_values(array_filter($this->calls, static fn (array $c): bool => str_contains($c['path'], '/releases/latest')));
    }

    public function starredCalls(): array
    {
        return array_values(array_filter($this->calls, static fn (array $c): bool => $c['path'] === '/user/starred'));
    }

    public function transport(): \Closure
    {
        return function (array $spec): array {
            $url = (string) $spec['url'];
            $path = (string) parse_url($url, PHP_URL_PATH);
            $query = [];
            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

            /** @var string[] $headers */
            $headers = $spec['headers'];

            $this->calls[] = ['path' => $path, 'query' => $query, 'headers' => $headers];

            if ($this->networkFailure) {
                return ['status' => 0, 'headers' => [], 'body' => '', 'error' => 'Operation timed out'];
            }

            if ($path === '/user/starred') {
                if ($this->starredFailure !== null) {
                    return $this->response($this->starredFailure['status'], [], $this->starredFailure['body'] ?? '');
                }

                $perPage = max(1, (int) ($query['per_page'] ?? 30));
                $page = max(1, (int) ($query['page'] ?? 1));
                $slice = array_slice($this->starred, ($page - 1) * $perPage, $perPage);

                $items = array_map(static fn (array $repo): array => ['repo' => $repo], $slice);

                $respHeaders = $this->rateHeaders();
                if ($page * $perPage < count($this->starred)) {
                    $next = 'https://api.github.com/user/starred?per_page=' . $perPage . '&page=' . ($page + 1);
                    $respHeaders['link'] = '<' . $next . '>; rel="next", <' . $next . '>; rel="last"';
                }

                return $this->response(200, $respHeaders, json_encode($items, JSON_UNESCAPED_SLASHES));
            }

            if (preg_match('#^/repos/([^/]+)/([^/]+)/releases/latest$#', $path, $m) === 1) {
                $fullName = $m[1] . '/' . $m[2];
                $scenario = $this->releases[$fullName] ?? ['status' => 404];
                $status = (int) $scenario['status'];

                if ($status === 304) {
                    return ['status' => 304, 'headers' => $this->rateHeaders() + ['etag' => (string) ($scenario['etag'] ?? '"etag-304"')], 'body' => '', 'error' => null];
                }

                if ($status === 200) {
                    $etag = $scenario['etag'] ?? null;
                    $inm = $this->ifNoneMatch($headers);
                    if ($etag !== null && $inm !== null && $inm === $etag) {
                        return ['status' => 304, 'headers' => $this->rateHeaders() + ['etag' => $etag], 'body' => '', 'error' => null];
                    }

                    $respHeaders = $this->rateHeaders();
                    if ($etag !== null) {
                        $respHeaders['etag'] = $etag;
                    }

                    return $this->response(200, $respHeaders, json_encode($scenario['release'], JSON_UNESCAPED_SLASHES));
                }

                if ($status === 403 || $status === 429) {
                    $respHeaders = $scenario['rate_limited'] ?? false
                        ? ['x-ratelimit-remaining' => '0', 'x-ratelimit-limit' => '5000', 'x-ratelimit-reset' => (string) (time() + 120)]
                        : $this->rateHeaders();

                    return $this->response(
                        $status,
                        $respHeaders,
                        json_encode(['message' => $scenario['rate_limited'] ?? false
                            ? 'API rate limit exceeded for user ID'
                            : 'Resource not accessible by personal access token'])
                    );
                }

                $body = $status === 404 ? json_encode(['message' => 'Not Found']) : json_encode(['message' => 'Server Error']);
                return $this->response($status, $this->rateHeaders(), $body);
            }

            return $this->response(404, [], json_encode(['message' => 'Not Found']));
        };
    }

    private function ifNoneMatch(array $headers): ?string
    {
        foreach ($headers as $header) {
            if (stripos($header, 'If-None-Match:') === 0) {
                return trim(substr($header, strlen('If-None-Match:')));
            }
        }
        return null;
    }

    private function rateHeaders(): array
    {
        return [
            'x-ratelimit-remaining' => (string) $this->rateRemaining,
            'x-ratelimit-limit' => (string) $this->rateLimit,
            'x-ratelimit-reset' => (string) ($this->rateReset ?? (time() + 3600)),
        ];
    }

    private function response(int $status, array $headers, string $body): array
    {
        return ['status' => $status, 'headers' => $headers, 'body' => $body, 'error' => null];
    }
}
