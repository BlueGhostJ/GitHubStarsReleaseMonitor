<?php
declare(strict_types=1);

/**
 * 本地联调用的「假 GitHub API 服务」。
 * 只在开发机上使用，不参与生产部署。
 *
 * 启动：
 *   php -S 127.0.0.1:8898 tests/fake-github-server.php
 *
 * 然后在 config.local.php 中把 github_api_base 指向 http://127.0.0.1:8898
 * （回环地址默认允许 http，其余地址仍强制 https）。
 *
 * 场景由 tests/fake-state.json 控制：
 * {
 *   "starred": [{"full_name": "alpha/one", "private": false}],
 *   "releases": {
 *      "alpha/one": {"status": 200, "tag": "v1.2.0", "published": "-2 days", "etag": "\"e1\"", "body": "notes"},
 *      "beta/two":  {"status": 404}
 *   }
 * }
 */

const FAKE_STATE = __DIR__ . '/fake-state.json';

$path = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$query = [];
parse_str((string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_QUERY), $query);

$state = ['starred' => [], 'releases' => []];
if (is_file(FAKE_STATE)) {
    $decoded = json_decode((string) file_get_contents(FAKE_STATE), true);
    if (is_array($decoded)) {
        $state = array_merge($state, $decoded);
    }
}

header('Content-Type: application/json; charset=utf-8');
header('X-RateLimit-Limit: 5000');
header('X-RateLimit-Remaining: 4998');
header('X-RateLimit-Reset: ' . (time() + 3600));

if ($path === '/user/starred') {
    $perPage = max(1, (int) ($query['per_page'] ?? 30));
    $page = max(1, (int) ($query['page'] ?? 1));
    $starred = array_values($state['starred']);
    $slice = array_slice($starred, ($page - 1) * $perPage, $perPage);

    if ($page * $perPage < count($starred)) {
        header('Link: <http://127.0.0.1:8898/user/starred?per_page=' . $perPage . '&page=' . ($page + 1) . '>; rel="next"');
    }

    $items = [];
    foreach ($slice as $repo) {
        $full = (string) $repo['full_name'];
        $items[] = ['repo' => [
            'id' => crc32($full),
            'full_name' => $full,
            'html_url' => 'https://github.com/' . $full,
            'private' => (bool) ($repo['private'] ?? false),
            'description' => 'fake repo',
            'stargazers_count' => 42,
        ]];
    }

    echo json_encode($items, JSON_UNESCAPED_SLASHES);
    exit;
}

if (preg_match('#^/repos/([^/]+)/([^/]+)/releases/latest$#', $path, $m) === 1) {
    $full = $m[1] . '/' . $m[2];
    $scenario = $state['releases'][$full] ?? ['status' => 404];
    $status = (int) ($scenario['status'] ?? 404);

    if ($status === 200) {
        $etag = (string) ($scenario['etag'] ?? '"etag-' . md5($full) . '"');
        $inm = $_SERVER['HTTP_IF_NONE_MATCH'] ?? '';
        if ($inm === $etag) {
            http_response_code(304);
            header('ETag: ' . $etag);
            exit;
        }

        $published = (string) ($scenario['published'] ?? '-1 day');
        $publishedAt = (new DateTimeImmutable($published))->format('Y-m-d\TH:i:s\Z');
        $tag = (string) ($scenario['tag'] ?? 'v1.0.0');

        header('ETag: ' . $etag);
        echo json_encode([
            'id' => crc32($full . $tag),
            'tag_name' => $tag,
            'name' => 'Release ' . $tag,
            'body' => (string) ($scenario['body'] ?? "更新说明：$tag"),
            'published_at' => $publishedAt,
            'created_at' => $publishedAt,
            'html_url' => 'https://github.com/' . $full . '/releases/tag/' . $tag,
            'draft' => false,
            'prerelease' => false,
        ], JSON_UNESCAPED_SLASHES);
        exit;
    }

    http_response_code($status);
    echo json_encode(['message' => $status === 404 ? 'Not Found' : 'Error']);
    exit;
}

http_response_code(404);
echo json_encode(['message' => 'Not Found']);
