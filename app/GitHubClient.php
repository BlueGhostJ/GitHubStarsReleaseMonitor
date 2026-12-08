<?php
declare(strict_types=1);

namespace App;

/**
 * GitHub REST API 客户端（PHP 原生 cURL）。
 *
 * 职责：
 *  - 统一注入 Authorization / User-Agent / X-GitHub-Api-Version
 *  - 自动分页（依据 Link 响应头）
 *  - ETag 条件请求（If-None-Match）
 *  - 读取 X-RateLimit-*、Retry-After，限流与 5xx 有界退避重试
 *  - 把 HTTP 结果归类为：成功 / 未修改 / 无权限 / 限流 / 网络错误 / 服务端错误
 *
 * 说明：可注入 $transport 便于单元测试（模拟 GitHub）。
 */
final class GitHubClient
{
    /** @var array{remaining:?int,limit:?int,reset:?int,used:?int,updated_at:?string} */
    private array $rate = ['remaining' => null, 'limit' => null, 'reset' => null, 'used' => null, 'updated_at' => null];

    public function __construct(
        private Config $config,
        private ?\Closure $transport = null
    ) {
    }

    public function rateState(): array
    {
        return $this->rate;
    }

    public function buildUrl(string $path, array $query = []): string
    {
        $base = rtrim((string) $this->config->get('github_api_base', 'https://api.github.com'), '/');
        $url = $base . '/' . ltrim($path, '/');
        if ($query !== []) {
            $url .= '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        }
        return $url;
    }

    /**
     * 执行一次 API 调用（内部含有限次退避重试）。
     *
     * @param array{headers?:string[]} $options
     * @return array{status:int,headers:array<string,string>,body:string,error:?string,rate:array}
     */
    public function request(string $method, string $path, array $query = [], array $options = []): array
    {
        $url = $this->buildUrl($path, $query);
        $headers = $this->defaultHeaders();
        foreach ($options['headers'] ?? [] as $extra) {
            $headers[] = $extra;
        }

        $maxRetries = (int) $this->config->get('max_retries', 2);
        $attempt = 0;
        $secondaryAttempt = 0;

        while (true) {
            $response = $this->send($method, $url, $headers);
            $status = (int) $response['status'];
            $responseHeaders = $response['headers'];
            $body = (string) $response['body'];
            $error = $response['error'];
            $this->updateRate($responseHeaders);

            // 网络层错误
            if ($error !== null && $status === 0) {
                if ($attempt < $maxRetries) {
                    $attempt++;
                    $this->sleepBackoff($attempt);
                    continue;
                }
                return $this->result(0, $responseHeaders, '', $error);
            }

            // 服务端 5xx
            if ($status >= 500 && $attempt < $maxRetries) {
                $attempt++;
                $this->sleepBackoff($attempt);
                continue;
            }

            // 限流（主限流不再重试，交给上层暂停任务）
            if ($this->isRateLimited($status, $responseHeaders, $body)) {
                if (!$this->isPrimaryRateLimited($responseHeaders) && $secondaryAttempt < 2) {
                    $secondaryAttempt++;
                    $wait = $this->retryAfterSeconds($responseHeaders);
                    $wait = $wait > 0 ? min($wait, 5) : min(1 << $secondaryAttempt, 4);
                    sleep($wait);
                    continue;
                }
            }

            return $this->result($status, $responseHeaders, $body, null);
        }
    }

    /** @return array{status:int,headers:array<string,string>,body:string,error:?string,rate:array} */
    private function result(int $status, array $headers, string $body, ?string $error): array
    {
        return [
            'status' => $status,
            'headers' => $headers,
            'body' => $body,
            'error' => $error,
            'rate' => $this->rate,
        ];
    }

    private function defaultHeaders(): array
    {
        $headers = [
            'Accept: application/vnd.github+json',
            'User-Agent: ' . (string) $this->config->get('user_agent', 'GitHubStarsReleaseMonitor/1.0'),
            'X-GitHub-Api-Version: ' . (string) $this->config->get('github_api_version', '2026-03-10'),
        ];

        $token = $this->config->token();
        if ($token !== '') {
            $headers[] = 'Authorization: Bearer ' . $token;
        }

        return $headers;
    }

    /**
     * @return array{status:int,headers:array<string,string>,body:string,error:?string}
     */
    private function send(string $method, string $url, array $headers): array
    {
        if ($this->transport !== null) {
            /** @var array $response */
            $response = ($this->transport)([
                'method' => $method,
                'url' => $url,
                'headers' => $headers,
                'timeout' => (int) $this->config->get('timeout', 20),
            ]);

            return [
                'status' => (int) ($response['status'] ?? 0),
                'headers' => array_change_key_case((array) ($response['headers'] ?? []), CASE_LOWER),
                'body' => (string) ($response['body'] ?? ''),
                'error' => $response['error'] ?? null,
            ];
        }

        return $this->curlSend($method, $url, $headers);
    }

    /**
     * @return array{status:int,headers:array<string,string>,body:string,error:?string}
     */
    private function curlSend(string $method, string $url, array $headers): array
    {
        if (!function_exists('curl_init')) {
            throw new GitHubException('config_error', 'PHP cURL 扩展未启用，无法访问 GitHub API（请安装并启用 php-curl）');
        }

        $responseHeaders = [];
        $handle = curl_init();
        if ($handle === false) {
            throw new GitHubException('config_error', 'cURL 初始化失败');
        }

        curl_setopt_array($handle, [
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER => false,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_TIMEOUT => (int) $this->config->get('timeout', 20),
            CURLOPT_CONNECTTIMEOUT => (int) $this->config->get('connect_timeout', 10),
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_ENCODING => '',
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_PROTOCOLS => $this->allowedProtocols($url),
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$responseHeaders): int {
                $trimmed = trim($line);
                if ($trimmed === '') {
                    return strlen($line);
                }
                if (stripos($trimmed, 'HTTP/') === 0) {
                    $responseHeaders = [];
                    return strlen($line);
                }
                $pos = strpos($trimmed, ':');
                if ($pos !== false) {
                    $name = strtolower(trim(substr($trimmed, 0, $pos)));
                    $value = trim(substr($trimmed, $pos + 1));
                    $responseHeaders[$name] = $value;
                }
                return strlen($line);
            },
        ]);

        $body = curl_exec($handle);
        $errno = curl_errno($handle);
        $error = $errno !== 0 ? curl_error($handle) : null;
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);

        if ($body === false) {
            $body = '';
            $error ??= 'cURL 请求失败';
        }

        return [
            'status' => $status,
            'headers' => $responseHeaders,
            'body' => (string) $body,
            'error' => $error,
        ];
    }

    private function sleepBackoff(int $attempt): void
    {
        sleep(min(1 << max(0, $attempt - 1), 4));
    }

    /**
     * 默认只允许 HTTPS。
     * 例外：API 基地址是本地回环地址（用于本地联调/测试），
     * 或显式开启 allow_insecure_api。
     */
    private function allowedProtocols(string $url): int
    {
        if ((bool) $this->config->get('allow_insecure_api', false)) {
            return CURLPROTO_HTTPS | CURLPROTO_HTTP;
        }

        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        if ($scheme === 'http' && in_array($host, ['127.0.0.1', 'localhost', '::1'], true)) {
            return CURLPROTO_HTTPS | CURLPROTO_HTTP;
        }

        return CURLPROTO_HTTPS;
    }

    private function updateRate(array $headers): void
    {
        $hasRateInfo = isset($headers['x-ratelimit-remaining']) || isset($headers['x-ratelimit-limit']);
        if ($headers !== []) {
            $this->applyRateHeaders($headers);
        }
        if ($hasRateInfo) {
            $this->rate['updated_at'] = Support::iso();
        }
    }

    private function applyRateHeaders(array $headers): void
    {
        foreach (['remaining' => 'x-ratelimit-remaining', 'limit' => 'x-ratelimit-limit', 'reset' => 'x-ratelimit-reset', 'used' => 'x-ratelimit-used'] as $key => $header) {
            if (isset($headers[$header]) && is_numeric($headers[$header])) {
                $this->rate[$key] = (int) $headers[$header];
            }
        }
    }

    private function isPrimaryRateLimited(array $headers): bool
    {
        return isset($headers['x-ratelimit-remaining']) && (int) $headers['x-ratelimit-remaining'] === 0;
    }

    public function isRateLimited(int $status, array $headers, string $body): bool
    {
        if ($status === 429) {
            return true;
        }
        if ($status !== 403) {
            return false;
        }
        if ($this->isPrimaryRateLimited($headers)) {
            return true;
        }
        if (isset($headers['retry-after'])) {
            return true;
        }
        $lower = strtolower($body);
        return str_contains($lower, 'rate limit')
            || str_contains($lower, 'abuse detection')
            || str_contains($lower, 'secondary rate');
    }

    private function retryAfterSeconds(array $headers): int
    {
        if (isset($headers['retry-after']) && is_numeric($headers['retry-after'])) {
            return max(0, (int) $headers['retry-after']);
        }
        if (isset($headers['x-ratelimit-reset']) && is_numeric($headers['x-ratelimit-reset'])) {
            return max(0, (int) $headers['x-ratelimit-reset'] - time());
        }
        return 0;
    }

    /** 距离主限流恢复还有多少秒（无信息时返回 60）。 */
    public function rateResetIn(?array $rate = null): int
    {
        $rate ??= $this->rate;
        $reset = $rate['reset'] ?? null;
        if (!is_int($reset)) {
            return 60;
        }
        return max(5, $reset - time());
    }

    private function apiErrorMessage(array $response): string
    {
        $body = (string) ($response['body'] ?? '');
        if ($body !== '') {
            $decoded = json_decode($body, true);
            if (is_array($decoded)) {
                $message = $decoded['message'] ?? '';
                if (is_string($message) && $message !== '') {
                    return '：' . $message;
                }
            }
        }
        return '';
    }

    public function classify(array $response): string
    {
        $status = (int) $response['status'];
        $headers = $response['headers'] ?? [];
        $body = (string) ($response['body'] ?? '');

        if ($status === 0) {
            return 'network_error';
        }
        if ($status === 401) {
            return 'auth_error';
        }
        if ($status === 404) {
            return 'not_found';
        }
        if ($this->isRateLimited($status, $headers, $body)) {
            return 'rate_limited';
        }
        if ($status === 403) {
            return 'forbidden';
        }
        if ($status >= 500) {
            return 'server_error';
        }
        return 'http_error';
    }

    /**
     * 把响应断言为成功，否则抛出带类型的 GitHubException。
     */
    public function assertOk(array $response, string $context): array
    {
        $status = (int) $response['status'];
        if ($status >= 200 && $status < 300) {
            return $response;
        }

        $kind = $this->classify($response);
        $retryAfter = null;
        if ($kind === 'rate_limited') {
            $retryAfter = $this->retryAfterSeconds($response['headers'] ?? []);
            if ($retryAfter <= 0) {
                $retryAfter = $this->rateResetIn($response['rate'] ?? null);
            }
        }

        throw new GitHubException(
            $kind,
            $context . '（HTTP ' . $status . '）' . $this->apiErrorMessage($response),
            $status,
            $retryAfter
        );
    }

    /**
     * 获取当前账号 Star 的全部仓库（自动分页）。
     *
     * @return array<int,array{id:?int,full_name:string,html_url:string,private:bool,description:?string,stargazers_count:?int}>
     */
    public function getAllStarred(): array
    {
        $repos = [];
        $page = 1;
        $maxPages = 60; // 安全上限：60 * 100 = 6000 个 Star

        while ($page <= $maxPages) {
            $response = $this->request('GET', '/user/starred', ['per_page' => 100, 'page' => $page]);
            $this->assertOk($response, '获取 Star 仓库列表失败');

            $items = json_decode((string) $response['body'], true);
            if (!is_array($items)) {
                throw new GitHubException('server_error', 'Star 仓库列表响应格式异常');
            }
            if ($items === []) {
                break;
            }

            foreach ($items as $item) {
                $repo = is_array($item) && isset($item['repo']) && is_array($item['repo']) ? $item['repo'] : $item;
                if (!is_array($repo) || empty($repo['full_name']) || !is_string($repo['full_name'])) {
                    continue;
                }
                $fullName = $repo['full_name'];
                $repos[$fullName] = [
                    'id' => isset($repo['id']) ? (int) $repo['id'] : null,
                    'full_name' => $fullName,
                    'html_url' => (string) ($repo['html_url'] ?? 'https://github.com/' . $fullName),
                    'private' => (bool) ($repo['private'] ?? false),
                    'description' => isset($repo['description']) ? (string) $repo['description'] : null,
                    'stargazers_count' => isset($repo['stargazers_count']) ? (int) $repo['stargazers_count'] : null,
                ];
            }

            $next = Support::parseNextLink($response['headers']['link'] ?? null);
            if ($next === null) {
                break;
            }
            $page++;
        }

        return array_values($repos);
    }

    /**
     * 获取仓库最新“正式” Release（GitHub 会排除 Draft 与 Prerelease）。
     *
     * @return array{status:int,headers:array<string,string>,body:string,error:?string,rate:array,json:mixed}
     */
    public function getLatestRelease(string $fullName, ?string $etag = null): array
    {
        if (!Support::isValidRepoName($fullName)) {
            throw new GitHubException('invalid_input', '非法的仓库名称：' . $fullName);
        }

        $headers = [];
        if ($etag !== null && $etag !== '') {
            $headers[] = 'If-None-Match: ' . $etag;
        }

        $response = $this->request('GET', '/repos/' . $fullName . '/releases/latest', [], ['headers' => $headers]);
        $response['json'] = $response['body'] !== '' ? json_decode($response['body'], true) : null;

        return $response;
    }

    /**
     * Token 连通性检测。区分：未配置 / 无效或过期 / 权限不足 / 被限流 / 网络错误 / 正常。
     */
    public function testToken(): array
    {
        if (!$this->config->hasToken()) {
            return [
                'state' => 'no_token',
                'ok' => false,
                'message' => '未配置 GitHub Token，请在 config.local.php 中设置 github_token',
                'rate' => $this->rate,
            ];
        }

        try {
            $response = $this->request('GET', '/user/starred', ['per_page' => 1, 'page' => 1]);
        } catch (\Throwable $e) {
            return [
                'state' => 'network_error',
                'ok' => false,
                'message' => '无法连接 GitHub API：' . $e->getMessage(),
                'rate' => $this->rate,
            ];
        }

        $status = (int) $response['status'];
        $kind = $this->classify($response);
        $body = json_decode((string) $response['body'], true);
        $apiMessage = is_array($body) && isset($body['message']) && is_string($body['message']) ? $body['message'] : '';

        if ($status === 0) {
            return [
                'state' => 'network_error',
                'ok' => false,
                'message' => '网络错误：' . ($response['error'] ?? '无法连接 GitHub API'),
                'rate' => $this->rate,
            ];
        }

        if ($status >= 200 && $status < 300) {
            return [
                'state' => 'ok',
                'ok' => true,
                'message' => 'Token 有效，可读取当前账号的 Star 列表',
                'rate' => $this->rate,
                'http_status' => $status,
            ];
        }

        $scopes = $response['headers']['x-oauth-scopes'] ?? null;

        if ($status === 401) {
            return [
                'state' => 'invalid_token',
                'ok' => false,
                'message' => 'Token 无效或已过期（HTTP 401，GitHub 提示：' . ($apiMessage !== '' ? $apiMessage : 'Bad credentials') . '）',
                'rate' => $this->rate,
                'http_status' => $status,
            ];
        }

        if ($kind === 'rate_limited') {
            return [
                'state' => 'rate_limited',
                'ok' => false,
                'message' => 'GitHub API 请求被限流，请在 ' . $this->rateResetIn($response['rate'] ?? null) . ' 秒后重试',
                'rate' => $this->rate,
                'http_status' => $status,
            ];
        }

        if ($status === 403 || $status === 404) {
            return [
                'state' => 'insufficient_scope',
                'ok' => false,
                'message' => 'Token 权限不足：需要 User permissions → Starring: Read-only'
                    . ($apiMessage !== '' ? '（GitHub 提示：' . $apiMessage . '）' : '')
                    . ($scopes !== null ? '（当前 scopes：' . ($scopes === '' ? '空' : $scopes) . '）' : ''),
                'rate' => $this->rate,
                'http_status' => $status,
            ];
        }

        if ($status >= 500) {
            return [
                'state' => 'github_error',
                'ok' => false,
                'message' => 'GitHub 服务端错误（HTTP ' . $status . '），请稍后重试',
                'rate' => $this->rate,
                'http_status' => $status,
            ];
        }

        return [
            'state' => 'error',
            'ok' => false,
            'message' => 'Token 检测失败（HTTP ' . $status . '）' . ($apiMessage !== '' ? '：' . $apiMessage : ''),
            'rate' => $this->rate,
            'http_status' => $status,
        ];
    }
}
