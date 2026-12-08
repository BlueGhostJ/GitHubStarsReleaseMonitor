<?php
declare(strict_types=1);

/**
 * 模拟测试（不访问真实 GitHub，不依赖数据库/Redis/Cron）。
 *
 * 运行： php tests/run-tests.php
 * 覆盖：新增 Star、取消 Star、无 Release、304、发布新版本、24 小时跳过、
 *       半年内强制检查、单项目手动检查、API 失败保留旧数据、限流、任务恢复、
 *       JSON 损坏保护、并发锁、CSRF、Token 检测等。
 */

require_once __DIR__ . '/../app/bootstrap.php';
require_once __DIR__ . '/FakeGitHub.php';

use App\App;
use App\AppException;
use App\Config;
use App\GitHubClient;
use App\JsonStorage;
use App\Security;
use App\StorageException;
use App\Support;

/* ============================== 测试框架 ============================== */

final class T
{
    public static int $passed = 0;
    public static int $failed = 0;
    /** @var string[] */
    public static array $failures = [];
    public static string $current = '';
    /** @var string[] */
    public static array $temps = [];

    public static function test(string $name, callable $fn): void
    {
        self::$current = $name;
        try {
            $fn();
            self::$passed++;
            echo "  \033[32m✔\033[0m " . $name . PHP_EOL;
        } catch (\Throwable $e) {
            self::$failed++;
            self::$failures[] = $name . ' — ' . $e->getMessage();
            echo "  \033[31m✘\033[0m " . $name . PHP_EOL;
            echo "      " . $e->getMessage() . PHP_EOL;
        }
    }

    public static function ok(bool $condition, string $message): void
    {
        if (!$condition) {
            throw new \RuntimeException($message);
        }
    }

    public static function same(mixed $expected, mixed $actual, string $message): void
    {
        if ($expected !== $actual) {
            throw new \RuntimeException($message . '（期望 ' . var_export($expected, true) . '，实际 ' . var_export($actual, true) . '）');
        }
    }

    public static function throws(callable $fn, string $message, ?string $expectedClass = null): \Throwable
    {
        try {
            $fn();
        } catch (\Throwable $e) {
            if ($expectedClass !== null && !($e instanceof $expectedClass)) {
                throw new \RuntimeException($message . '（异常类型不符：' . get_class($e) . '）');
            }
            return $e;
        }
        throw new \RuntimeException($message . '（未抛出异常）');
    }

    public static function cleanup(): void
    {
        foreach (self::$temps as $dir) {
            if (is_dir($dir)) {
                self::removeDir($dir);
            }
        }
    }

    private static function removeDir(string $dir): void
    {
        $items = @scandir($dir);
        if ($items === false) {
            return;
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            if (is_dir($path)) {
                self::removeDir($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }
}

/* ============================== 辅助函数 ============================== */

/**
 * @return array{0:App,1:FakeGitHub,2:string}
 */
function makeEnv(array $overrides = []): array
{
    static $seq = 0;
    $seq++;
    $base = sys_get_temp_dir() . '/gsrm-test-' . getmypid() . '-' . $seq . '-' . bin2hex(random_bytes(3));
    $storage = $base . '/storage';
    $logs = $base . '/logs';

    if (!is_dir($storage)) {
        mkdir($storage, 0777, true);
    }
    if (!is_dir($logs)) {
        mkdir($logs, 0777, true);
    }
    T::$temps[] = $base;

    $config = Config::fromArray(array_merge([
        'github_token' => 'test-token',
        'storage_dir' => $storage,
        'log_dir' => $logs,
        'timezone' => 'UTC',
        'batch_size' => 2,
        'stale_months' => 6,
        'old_repo_check_interval' => 86400,
        'max_retries' => 0,
        'github_api_base' => 'https://api.github.com',
    ], $overrides));

    $fake = new FakeGitHub();
    $app = App::build($config, $fake->transport());

    return [$app, $fake, $storage];
}

function isoAgo(string $modifier): string
{
    return Support::iso(new \DateTimeImmutable($modifier));
}

function releasePayload(string $tag, string $publishedAt, int $id = 1): array
{
    return [
        'id' => $id,
        'tag_name' => $tag,
        'name' => 'Release ' . $tag,
        'body' => '## 更新内容' . PHP_EOL . '- 修复若干问题（' . $tag . '）',
        'published_at' => $publishedAt,
        'created_at' => $publishedAt,
        'html_url' => 'https://github.com/demo/demo/releases/tag/' . $tag,
        'draft' => false,
        'prerelease' => false,
    ];
}

function seedRepo(App $app, string $fullName, array $overrides = []): array
{
    $repo = array_merge([
        'id' => crc32($fullName),
        'full_name' => $fullName,
        'html_url' => 'https://github.com/' . $fullName,
        'private' => false,
        'description' => '',
        'release' => null,
        'etag' => null,
        'last_checked_at' => null,
        'last_attempt_at' => null,
        'check_status' => 'pending',
        'last_error' => null,
        'last_http_status' => null,
        'discovered_at' => Support::iso(),
    ], $overrides);

    $app->storage->transaction('repos', static function (array $data) use ($fullName, $repo): array {
        $data[$fullName] = $repo;
        ksort($data);
        return $data;
    });

    return $repo;
}

function starAll(App $app, FakeGitHub $fake): void
{
    foreach ($app->repos->all() as $name => $repo) {
        $fake->addStarred((string) $name, (bool) ($repo['private'] ?? false));
    }
}

function runJobToEnd(App $app, string $jobId, int $maxRounds = 50): array
{
    $last = ['done' => false];
    for ($i = 0; $i < $maxRounds; $i++) {
        $last = $app->refresh->batch($jobId);
        if (!empty($last['done']) || !empty($last['paused'])) {
            break;
        }
    }
    return $last;
}

echo PHP_EOL . "GitHub Star Release Monitor — 模拟测试" . PHP_EOL;
echo str_repeat('=', 64) . PHP_EOL;

/* ============================== 1. 时间窗口 ============================== */

echo PHP_EOL . "1) 时间窗口与日历月" . PHP_EOL;

T::test('六个日历月按日历计算（月末收敛）', function (): void {
    $now = new \DateTimeImmutable('2026-03-31 12:00:00', new \DateTimeZone('UTC'));
    $cutoff = Support::monthsAgo($now, 6);
    T::same('2025-09-30 12:00:00', $cutoff->format('Y-m-d H:i:s'), '3 月 31 日回退 6 个月应为 9 月 30 日');

    $now2 = new \DateTimeImmutable('2026-08-31 00:00:00', new \DateTimeZone('UTC'));
    T::same('2026-02-28', Support::monthsAgo($now2, 6)->format('Y-m-d'), '8 月 31 日回退 6 个月应为 2 月 28 日');

    $now3 = new \DateTimeImmutable('2026-12-08 10:00:00', new \DateTimeZone('UTC'));
    T::same('2026-06-08', Support::monthsAgo($now3, 6)->format('Y-m-d'), '常规回退应精确到同一天');
});

/* ============================== 2. Star 列表同步 ============================== */

echo PHP_EOL . "2) Star 列表同步（新增 / 取消）" . PHP_EOL;

T::test('新增 Star：创建记录并标记为待检查', function (): void {
    [$app, $fake] = makeEnv();
    $fake->addStarred('alpha/one');
    $fake->addStarred('beta/two', true);

    $result = $app->repos->syncStars();
    T::same(2, $result['total'], '同步后仓库总数');
    T::same(['alpha/one', 'beta/two'], $result['added'], '新增仓库列表');
    T::same([], $result['removed'], '不应有取消 Star 的仓库');

    $repos = $app->repos->all();
    T::same(null, $repos['alpha/one']['release'], '新仓库 release 应为 null');
    T::same(null, $repos['alpha/one']['last_checked_at'], '新仓库 last_checked_at 应为 null');
    T::same('pending', $repos['alpha/one']['check_status'], '新仓库状态应为 pending');
    T::same(true, $repos['beta/two']['private'], '私有仓库标记应保留');
});

T::test('取消 Star：从 repos.json 中删除', function (): void {
    [$app, $fake] = makeEnv();
    seedRepo($app, 'alpha/one', ['release' => releasePayload('v1', isoAgo('-2 days'))]);
    seedRepo($app, 'beta/two');

    $fake->addStarred('alpha/one');
    $result = $app->repos->syncStars();

    T::same(['beta/two'], $result['removed'], '被取消 Star 的仓库');
    T::same(1, $result['total'], '剩余仓库数');
    T::ok(!isset($app->repos->all()['beta/two']), 'repo.json 中不应再有 beta/two');
});

T::test('Star 列表分页（Link 响应头）完整拉取', function (): void {
    [$app, $fake] = makeEnv(['batch_size' => 100]);
    for ($i = 1; $i <= 205; $i++) {
        $fake->addStarred('owner/repo-' . $i);
    }

    $result = $app->repos->syncStars();
    T::same(205, $result['total'], '应拉取全部 205 个仓库');
    T::same(3, count($fake->starredCalls()), 'per_page=100 时应请求 3 页');
});

/* ============================== 3. 分层检查规则 ============================== */

echo PHP_EOL . "3) 分层检查规则（半年 / 24 小时）" . PHP_EOL;

T::test('最近半年内有 Release：忽略上次检查时间，必须检查', function (): void {
    [$app] = makeEnv();
    seedRepo($app, 'fresh/active', [
        'release' => releasePayload('v1.0.0', isoAgo('-30 days'), 1),
        'last_checked_at' => isoAgo('-1 minutes'),
        'check_status' => 'success',
    ]);

    $plan = $app->refresh->plan($app->repos->all());
    T::same(['fresh/active'], $plan['queue'], '半年内发布过的仓库必须进入检查队列');
    T::same('recent_release', $plan['decisions']['fresh/active']['reason'], '决策原因');
});

T::test('超过半年且 24 小时内检查过：跳过', function (): void {
    [$app] = makeEnv();
    seedRepo($app, 'old/checked', [
        'release' => releasePayload('v0.9.0', isoAgo('-13 months'), 2),
        'last_checked_at' => isoAgo('-2 hours'),
        'check_status' => 'success',
    ]);

    $plan = $app->refresh->plan($app->repos->all());
    T::same([], $plan['queue'], '不应进入检查队列');
    T::same(['old/checked'], $plan['skipped'], '应被跳过');
    T::same('checked_within_interval', $plan['decisions']['old/checked']['reason'], '跳过原因');
});

T::test('超过半年且到达 24 小时：检查；从未检查：立即检查', function (): void {
    [$app] = makeEnv();
    seedRepo($app, 'old/due', [
        'release' => releasePayload('v0.1.0', isoAgo('-400 days'), 3),
        'last_checked_at' => isoAgo('-25 hours'),
    ]);
    seedRepo($app, 'old/never', [
        'release' => releasePayload('v0.2.0', isoAgo('-11 months'), 4),
    ]);

    $plan = $app->refresh->plan($app->repos->all());
    T::same(['old/due', 'old/never'], $plan['queue'], '两者都应检查');
    T::same('stale_due', $plan['decisions']['old/due']['reason'], '到期原因');
    T::same('never_checked', $plan['decisions']['old/never']['reason'], '从未检查原因');
});

T::test('从未发布 Release：首次立即检查，24 小时内跳过', function (): void {
    [$app] = makeEnv();
    seedRepo($app, 'no/release-new');
    seedRepo($app, 'no/release-recent', [
        'check_status' => 'no_release',
        'last_checked_at' => isoAgo('-3 hours'),
    ]);
    seedRepo($app, 'no/release-old', [
        'check_status' => 'no_release',
        'last_checked_at' => isoAgo('-2 days'),
    ]);

    $plan = $app->refresh->plan($app->repos->all());
    sort($plan['queue']);
    T::same(['no/release-new', 'no/release-old'], $plan['queue'], '新仓库与超过 24 小时的应检查');
    T::same(['no/release-recent'], $plan['skipped'], '3 小时前已确认无 Release 的应跳过');
});

/* ============================== 4. 单仓库检查结果 ============================== */

echo PHP_EOL . "4) 单仓库检查与 ETag" . PHP_EOL;

T::test('HTTP 200：更新 Release、ETag 与检查时间', function (): void {
    [$app, $fake] = makeEnv();
    seedRepo($app, 'demo/repo');
    $fake->setRelease('demo/repo', releasePayload('v2.0.0', isoAgo('-1 hours'), 20), '"etag-20"');

    $result = $app->repos->checkOne('demo/repo');
    T::same('updated', $result['outcome']['outcome'], '检查结果');
    T::same(true, $result['outcome']['new_release'], '应识别为新 Release');

    $repo = $app->repos->find('demo/repo');
    T::same('v2.0.0', $repo['release']['tag_name'], 'Release 版本');
    T::same('"etag-20"', $repo['etag'], 'ETag 应保存');
    T::same('success', $repo['check_status'], '检查状态');
    T::ok($repo['last_checked_at'] !== null, '应写入检查时间');
    T::same(null, $repo['last_error'], '不应有错误信息');
});

T::test('HTTP 304：不覆盖数据，仅更新检查时间并发送 If-None-Match', function (): void {
    [$app, $fake] = makeEnv();
    seedRepo($app, 'demo/tag', [
        'release' => releasePayload('v1.5.0', isoAgo('-3 days'), 15),
        'etag' => '"etag-15"',
        'last_checked_at' => isoAgo('-5 hours'),
        'check_status' => 'success',
    ]);
    $fake->setRelease('demo/tag', releasePayload('v1.5.0', isoAgo('-3 days'), 15), '"etag-15"');

    $result = $app->repos->checkOne('demo/tag');
    T::same('unchanged', $result['outcome']['outcome'], '应为未修改');
    T::same(304, $result['outcome']['http_status'], 'HTTP 状态');

    $calls = $fake->releaseCalls();
    $sentIfNoneMatch = false;
    foreach ($calls[0]['headers'] as $header) {
        if (stripos($header, 'If-None-Match: "etag-15"') === 0) {
            $sentIfNoneMatch = true;
        }
    }
    T::ok($sentIfNoneMatch, '请求应携带 If-None-Match');

    $repo = $app->repos->find('demo/tag');
    T::same('v1.5.0', $repo['release']['tag_name'], 'Release 不应被清空');
    T::same('"etag-15"', $repo['etag'], 'ETag 应保留');
    T::ok(Support::secondsSince($repo['last_checked_at']) !== null, '检查时间应为有效时间');
});

T::test('发布新版本：Release 被替换并排序变化', function (): void {
    [$app, $fake] = makeEnv();
    seedRepo($app, 'demo/repo', [
        'release' => releasePayload('v1.0.0', isoAgo('-20 days'), 1),
        'etag' => '"etag-1"',
        'last_checked_at' => isoAgo('-7 days'),
        'check_status' => 'success',
    ]);
    $fake->setRelease('demo/repo', releasePayload('v1.1.0', isoAgo('-1 hours'), 2), '"etag-2"');

    $result = $app->repos->checkOne('demo/repo');
    T::same(true, $result['outcome']['new_release'], '应识别为新 Release');
    T::same('v1.1.0', $result['presented']['tag_name'], '返回给前端的版本');
    T::same('"etag-2"', $app->repos->find('demo/repo')['etag'], 'ETag 应更新');
});

T::test('公开仓库 404：确认无正式 Release，清空数据并记录检查时间', function (): void {
    [$app, $fake] = makeEnv();
    seedRepo($app, 'demo/none');
    $fake->setScenario('demo/none', 404);

    $result = $app->repos->checkOne('demo/none');
    T::same('no_release', $result['outcome']['outcome'], '结果类型');

    $repo = $app->repos->find('demo/none');
    T::same(null, $repo['release'], 'release 应为 null');
    T::same('no_release', $repo['check_status'], '检查状态');
    T::ok($repo['last_checked_at'] !== null, '404 也算成功检查，应更新时间');
    T::same(404, $repo['last_http_status'], 'HTTP 状态记录');
});

T::test('私有仓库 404：无法确认，标记异常且不覆盖旧数据', function (): void {
    [$app, $fake] = makeEnv();
    $oldRelease = releasePayload('v3.0.0', isoAgo('-200 days'), 30);
    $checkedAt = isoAgo('-3 days');
    seedRepo($app, 'corp/private', [
        'private' => true,
        'release' => $oldRelease,
        'etag' => '"etag-30"',
        'last_checked_at' => $checkedAt,
        'check_status' => 'success',
    ]);
    $fake->setScenario('corp/private', 404);

    $result = $app->repos->checkOne('corp/private');
    T::same('forbidden', $result['outcome']['outcome'], '结果类型');

    $repo = $app->repos->find('corp/private');
    T::same('v3.0.0', $repo['release']['tag_name'], '旧 Release 必须保留');
    T::same('forbidden', $repo['check_status'], '检查状态应为异常');
    T::same($checkedAt, $repo['last_checked_at'], '不应更新 last_checked_at');
    T::ok($repo['last_error'] !== null, '应记录错误说明');
});

/* ============================== 5. 失败与限流 ============================== */

echo PHP_EOL . "5) 失败处理与限流" . PHP_EOL;

T::test('HTTP 500：保留旧 Release 数据，不覆盖检查时间', function (): void {
    [$app, $fake] = makeEnv();
    $checkedAt = isoAgo('-6 hours');
    seedRepo($app, 'demo/flaky', [
        'release' => releasePayload('v1.2.3', isoAgo('-10 days'), 9),
        'etag' => '"etag-9"',
        'last_checked_at' => $checkedAt,
        'check_status' => 'success',
    ]);
    $fake->setScenario('demo/flaky', 500);

    $result = $app->repos->checkOne('demo/flaky');
    T::same('error', $result['outcome']['outcome'], '结果类型');

    $repo = $app->repos->find('demo/flaky');
    T::same('v1.2.3', $repo['release']['tag_name'], '旧 Release 必须保留');
    T::same('"etag-9"', $repo['etag'], 'ETag 应保留');
    T::same($checkedAt, $repo['last_checked_at'], 'last_checked_at 不得被覆盖');
    T::ok($repo['last_attempt_at'] !== null, '应写入 last_attempt_at');
    T::same('error', $repo['check_status'], '检查状态');
    T::ok($repo['last_error'] !== null, '应记录错误');
});

T::test('网络错误：保留旧数据并标记失败', function (): void {
    [$app, $fake] = makeEnv();
    seedRepo($app, 'demo/net', [
        'release' => releasePayload('v1.0.0', isoAgo('-40 days'), 11),
        'last_checked_at' => isoAgo('-1 days'),
    ]);
    $fake->networkFailure = true;

    $result = $app->repos->checkOne('demo/net');
    T::same('error', $result['outcome']['outcome'], '结果类型');
    T::same('v1.0.0', $app->repos->find('demo/net')['release']['tag_name'], '旧 Release 必须保留');
    T::same(0, $result['outcome']['http_status'], '网络错误无 HTTP 状态');
});

T::test('Token 失效（401）：不覆盖检查时间，并可中断整批任务', function (): void {
    [$app, $fake] = makeEnv();
    $authCheckedAt = isoAgo('-2 days');
    seedRepo($app, 'demo/auth', ['last_checked_at' => $authCheckedAt]);
    $fake->setScenario('demo/auth', 401);

    $result = $app->repos->checkOne('demo/auth');
    T::same('auth_error', $result['outcome']['outcome'], '结果类型');
    T::same(true, $result['outcome']['abort'], '应中断任务');
    T::same($authCheckedAt, $app->repos->find('demo/auth')['last_checked_at'], '不应更新检查时间');
});

T::test('限流（403 + remaining=0）：标记限流并给出等待时间', function (): void {
    [$app, $fake] = makeEnv();
    seedRepo($app, 'demo/limit', ['last_checked_at' => isoAgo('-2 days')]);
    $fake->setScenario('demo/limit', 403, ['rate_limited' => true]);

    $result = $app->repos->checkOne('demo/limit');
    T::same('rate_limited', $result['outcome']['outcome'], '结果类型');
    T::same(true, $result['outcome']['abort'], '应中断任务');
    T::ok(($result['outcome']['retry_after'] ?? 0) > 0, '应给出重试等待秒数');
    T::same('rate_limited', $app->repos->find('demo/limit')['check_status'], '状态记录');
});

/* ============================== 6. 分批刷新 ============================== */

echo PHP_EOL . "6) 分批全部刷新" . PHP_EOL;

T::test('分批刷新全流程：进度、计数、全局刷新时间', function (): void {
    [$app, $fake] = makeEnv(['batch_size' => 2]);
    seedRepo($app, 'a/one');
    seedRepo($app, 'b/two');
    seedRepo($app, 'c/three');
    starAll($app, $fake);

    $fake->setRelease('a/one', releasePayload('v1.0.0', isoAgo('-1 days'), 101), '"e-a"');
    $fake->setRelease('b/two', releasePayload('v2.0.0', isoAgo('-2 days'), 102), '"e-b"');
    $fake->setScenario('c/three', 404);

    $start = $app->refresh->start();
    T::same(false, $start['busy'], '应成功启动');
    T::same(3, $start['job']['total'], '队列长度');
    T::same(3, $start['plan']['queue'], '计划检查数');

    $first = $app->refresh->batch($start['job']['id']);
    T::same(false, $first['done'], '第一批后任务未结束');
    T::same(2, $first['batch']['processed'], '每批处理 batch_size 个');
    T::same(1, $first['job']['remaining'], '剩余 1 个');

    $second = $app->refresh->batch($start['job']['id']);
    T::same(true, $second['done'], '第二批后任务结束');
    T::same(3, $second['summary']['checked'], 'checked 计数');
    T::same(0, $second['summary']['failed'], 'failed 计数');
    T::same(2, $second['summary']['new_releases'], '新 Release 计数');
    T::same('success', $second['summary']['last_full_refresh_status'], '刷新状态');

    $sync = $app->refresh->sync();
    T::ok($sync['last_full_refresh_at'] !== null, '应写入全局刷新时间');
    T::same(null, $sync['refresh_job'], '任务结束应清空 job');
    T::same(2, $sync['total_releases'], '有 Release 的仓库数');
});

T::test('第二次刷新命中 ETag：304 不下载数据，但仍检查', function (): void {
    [$app, $fake] = makeEnv(['batch_size' => 5]);
    seedRepo($app, 'a/one', [
        'release' => releasePayload('v1.0.0', isoAgo('-2 days'), 201),
        'etag' => '"e-201"',
        'last_checked_at' => isoAgo('-1 hours'),
        'check_status' => 'success',
    ]);
    starAll($app, $fake);
    $fake->setRelease('a/one', releasePayload('v1.0.0', isoAgo('-2 days'), 201), '"e-201"');

    $start = $app->refresh->start();
    T::same(1, $start['job']['total'], '半年内发布的仓库每次都检查');

    $done = runJobToEnd($app, $start['job']['id']);
    T::same(true, $done['done'], '任务应结束');

    $calls = $fake->releaseCalls();
    T::same(1, count($calls), '只请求一次');
    T::ok(str_contains(implode('|', $calls[0]['headers']), 'If-None-Match: "e-201"'), '应发送 If-None-Match');
    T::same('v1.0.0', $app->repos->find('a/one')['release']['tag_name'], '数据保留');
});

T::test('刷新任务可中断后恢复；超时任务允许接管', function (): void {
    [$app, $fake] = makeEnv(['batch_size' => 1]);
    foreach (['a/one', 'b/two', 'c/three'] as $name) {
        seedRepo($app, $name);
    }
    starAll($app, $fake);
    foreach (['a/one', 'b/two', 'c/three'] as $name) {
        $fake->setScenario($name, 404);
    }

    $start = $app->refresh->start();
    $jobId = $start['job']['id'];

    // 模拟浏览器关闭：只处理一批就停止
    $app->refresh->batch($jobId);
    $pending = $app->refresh->currentJob();
    T::same(2, count($pending['queue']), '未完成的任务应保留剩余队列');

    // 直接启动新刷新会被拒绝
    $busy = $app->refresh->start();
    T::same(true, $busy['busy'], '存在进行中的任务时应拒绝重复启动');
    T::same($jobId, $busy['job']['id'], '应返回正在执行的任务 ID');

    // 恢复任务
    $done = runJobToEnd($app, $jobId, 10);
    T::same(true, $done['done'], '恢复后应能完成');
    T::same(3, $done['summary']['checked'], '全部仓库均被检查');

    // 超时任务可被新任务接管
    $app->storage->transaction('sync', static function (array $data): array {
        $data['refresh_job'] = [
            'id' => 'deadbeefdeadbeef',
            'started_at' => Support::iso(new \DateTimeImmutable('-40 minutes')),
            'updated_at' => Support::iso(new \DateTimeImmutable('-20 minutes')),
            'queue' => ['a/one'],
            'total' => 1,
            'checked' => 0,
            'skipped' => 0,
            'failed' => 0,
            'new_releases' => 0,
            'paused' => false,
            'pause_until' => null,
            'pause_reason' => null,
            'finished' => false,
        ];
        return $data;
    });

    $takeover = $app->refresh->start();
    T::same(false, $takeover['busy'], '超时任务应允许新任务接管');
    T::same(null, $takeover['job'], '系统刚检查过全部仓库，接管后应无待检查项目');
    T::same(0, $takeover['plan']['queue'], '队列为空（全部在检查间隔内）');
});

T::test('批处理遇限流：任务暂停并保留队列，解除后可继续', function (): void {
    [$app, $fake] = makeEnv(['batch_size' => 2]);
    seedRepo($app, 'r/one');
    seedRepo($app, 'r/two');
    starAll($app, $fake);
    $fake->setScenario('r/one', 403, ['rate_limited' => true]);
    $fake->setScenario('r/two', 404);

    $start = $app->refresh->start();
    $jobId = $start['job']['id'];

    $first = $app->refresh->batch($jobId);
    T::same(true, $first['paused'], '遇到限流应暂停');
    T::same('rate_limited', $first['halt_reason'], '暂停原因');
    T::ok(($first['retry_after'] ?? 0) > 0, '应给出等待秒数');
    T::same(1, $first['job']['remaining'], '未处理的仓库应留在队列中');

    $second = $app->refresh->batch($jobId);
    T::same(true, $second['paused'], '暂停期内继续暂停');
    T::same(0, $second['batch']['processed'], '暂停期内不处理任何仓库');

    // 模拟等待结束（或用户手动重试）
    $app->storage->transaction('sync', static function (array $data): array {
        if (isset($data['refresh_job'])) {
            $data['refresh_job']['pause_until'] = null;
            $data['refresh_job']['paused'] = false;
        }
        return $data;
    });
    $fake->setScenario('r/one', 404);

    $done = runJobToEnd($app, $jobId, 5);
    T::same(true, $done['done'], '限流解除后应能完成任务');
});

T::test('批处理遇 401：立即停止并保留剩余队列', function (): void {
    [$app, $fake] = makeEnv(['batch_size' => 3]);
    foreach (['a/x', 'b/y', 'c/z'] as $name) {
        seedRepo($app, $name);
    }
    starAll($app, $fake);
    foreach (['a/x', 'b/y', 'c/z'] as $name) {
        $fake->setScenario($name, 401);
    }

    $start = $app->refresh->start();
    $first = $app->refresh->batch($start['job']['id']);

    T::same(true, $first['paused'], 'Token 失效应停止任务');
    T::same('auth_error', $first['halt_reason'], '中断原因');
    T::same(1, $first['batch']['processed'], '只应处理第一个仓库');
    T::same(2, $first['job']['remaining'], '其余仓库保留在队列');
});

T::test('Star 列表获取失败：不清空已有 Release 数据', function (): void {
    [$app, $fake] = makeEnv();
    seedRepo($app, 'keep/me', [
        'release' => releasePayload('v9.9.9', isoAgo('-5 days'), 999),
        'last_checked_at' => isoAgo('-1 days'),
        'check_status' => 'success',
    ]);
    $fake->starredFailure = ['status' => 401, 'body' => json_encode(['message' => 'Bad credentials'])];

    T::throws(fn () => $app->refresh->start(), '刷新应抛出异常', AppException::class);

    $repo = $app->repos->find('keep/me');
    T::same('v9.9.9', $repo['release']['tag_name'], '旧数据必须保留');
    $sync = $app->refresh->sync();
    T::same('failed', $sync['last_full_refresh_status'], '刷新状态应为 failed');
    T::same(null, $sync['refresh_job'], '应清理任务');
});

/* ============================== 7. 单项目手动检查 ============================== */

echo PHP_EOL . "7) 单项目手动检查" . PHP_EOL;

T::test('单项目检查不修改全局刷新时间，也不影响其他仓库', function (): void {
    [$app, $fake] = makeEnv();
    $otherCheckedAt = isoAgo('-10 days');
    seedRepo($app, 'one/repo', [
        'release' => releasePayload('v1.0.0', isoAgo('-100 days'), 1),
        'last_checked_at' => $otherCheckedAt,
    ]);
    seedRepo($app, 'other/repo', [
        'release' => releasePayload('v5.0.0', isoAgo('-200 days'), 2),
        'last_checked_at' => $otherCheckedAt,
    ]);

    $globalTime = isoAgo('-3 hours');
    $app->storage->transaction('sync', static function (array $data) use ($globalTime): array {
        $data['last_full_refresh_at'] = $globalTime;
        $data['last_full_refresh_status'] = 'success';
        return $data;
    });

    $fake->setRelease('one/repo', releasePayload('v1.1.0', isoAgo('-1 minutes'), 3), '"etag-new"');

    $result = $app->repos->checkOne('one/repo');
    T::same('updated', $result['outcome']['outcome'], '检查结果');
    T::same(1, count($fake->releaseCalls()), '只请求被检查的那一个仓库');

    $sync = $app->refresh->sync();
    T::same($globalTime, $sync['last_full_refresh_at'], 'last_full_refresh_at 不得被修改');

    T::same('v5.0.0', $app->repos->find('other/repo')['release']['tag_name'], '其他仓库数据不受影响');
    T::same($otherCheckedAt, $app->repos->find('other/repo')['last_checked_at'], '其他仓库检查时间不受影响');
});

T::test('对不在 Star 列表中的仓库执行检查会被拒绝', function (): void {
    [$app] = makeEnv();
    seedRepo($app, 'known/repo');
    T::throws(fn () => $app->repos->checkOne('unknown/repo'), '应拒绝不在列表中的仓库', AppException::class);
    T::throws(fn () => $app->repos->checkOne('bad name!'), '应拒绝非法名称', AppException::class);
});

/* ============================== 8. 列表输出 ============================== */

echo PHP_EOL . "8) 列表输出与排序" . PHP_EOL;

T::test('仅输出有 Release 的仓库，并按 published_at 倒序', function (): void {
    [$app] = makeEnv();
    seedRepo($app, 'old/repo', ['release' => releasePayload('v1', isoAgo('-30 days'), 1)]);
    seedRepo($app, 'new/repo', ['release' => releasePayload('v2', isoAgo('-1 days'), 2)]);
    seedRepo($app, 'mid/repo', ['release' => releasePayload('v3', isoAgo('-7 days'), 3)]);
    seedRepo($app, 'none/repo');

    $list = $app->repos->releases();
    T::same(3, count($list), '没有 Release 的仓库不应出现在列表');
    T::same(['new/repo', 'mid/repo', 'old/repo'], array_column($list, 'repo'), '排序应为发布时间倒序');
    T::same(1, $app->repos->stats()['without_release'], '无 Release 统计');
});

T::test('Release body 超长时截断并标记', function (): void {
    [$app] = makeEnv();
    $long = str_repeat('很长的一段更新说明。', 3000);
    seedRepo($app, 'big/body', ['release' => array_merge(
        releasePayload('v1', isoAgo('-1 days'), 1),
        ['body' => $long]
    )]);

    $list = $app->repos->releases();
    T::same(true, $list[0]['body_truncated'], '应标记为已截断');
    T::ok(Support::charLength($list[0]['body']) <= 20000, 'body 长度应受限');
});

/* ============================== 9. 存储与并发 ============================== */

echo PHP_EOL . "9) 存储可靠性" . PHP_EOL;

T::test('repos.json 损坏：备份原文件、报错且不覆盖', function (): void {
    [$app, , $storage] = makeEnv();
    $path = $storage . '/repos.json';
    file_put_contents($path, '{"broken": [1,2,');

    T::throws(fn () => $app->storage->read('repos'), '应抛出存储异常', StorageException::class);

    T::same('{"broken": [1,2,', (string) file_get_contents($path), '原始文件不得被覆盖');
    $backups = glob($storage . '/backup/repos.corrupt.*.json') ?: [];
    T::ok(count($backups) === 1, '应生成一份备份文件');
});

T::test('sync.json 损坏：备份后重置，页面仍可用', function (): void {
    [$app, , $storage] = makeEnv();
    file_put_contents($storage . '/sync.json', 'not-json');

    $sync = $app->storage->read('sync');
    T::same('never', $sync['last_full_refresh_status'], '应重置为初始状态');
    T::ok($app->storage->lastWarning() !== null, '应给出告警');
    $backups = glob($storage . '/backup/sync.corrupt.*.json') ?: [];
    T::ok(count($backups) === 1, '应生成备份');
});

T::test('原子写入：JSON 始终可解析，且不含临时文件残留', function (): void {
    [$app, , $storage] = makeEnv();
    for ($i = 0; $i < 30; $i++) {
        $app->storage->write('repos', ['k' . $i => ['full_name' => 'a/b', 'release' => null]]);
        $raw = (string) file_get_contents($storage . '/repos.json');
        T::ok(is_array(json_decode($raw, true)), '写入后必须是合法 JSON');
    }
    $tmpFiles = glob($storage . '/*.tmp') ?: [];
    T::same(0, count($tmpFiles), '不应残留临时文件');
});

T::test('刷新锁互斥：同一时刻只允许一个刷新任务', function (): void {
    [$app, , $storage] = makeEnv();
    $second = new JsonStorage($storage);

    T::same(true, $app->storage->acquireRefreshLock(), '第一个应拿到锁');
    T::same(false, $second->acquireRefreshLock(), '第二个必须失败');

    $app->storage->releaseRefreshLock();
    T::same(true, $second->acquireRefreshLock(), '释放后可再次获取');
    $second->releaseRefreshLock();
});

T::test('事务嵌套会被显式拒绝（避免死锁）', function (): void {
    [$app] = makeEnv();
    T::throws(function () use ($app): void {
        $app->storage->transaction('repos', function (array $data) use ($app): array {
            $app->storage->transaction('sync', static fn (array $d): array => $d);
            return $data;
        });
    }, '嵌套事务应被拒绝', StorageException::class);
});

/* ============================== 10. 安全 ============================== */

echo PHP_EOL . "10) 安全（CSRF / Token 检测）" . PHP_EOL;

T::test('CSRF：错误的 token 被拒绝，正确的被接受', function (): void {
    $_SESSION['csrf_token'] = str_repeat('a', 64);

    $_SERVER['HTTP_X_CSRF_TOKEN'] = 'wrong-token';
    T::throws(static fn () => Security::validateCsrf(), '错误 token 必须被拒绝');

    $_SERVER['HTTP_X_CSRF_TOKEN'] = str_repeat('a', 64);
    Security::validateCsrf();
    T::ok(true, '正确 token 应通过');

    unset($_SERVER['HTTP_X_CSRF_TOKEN']);
});

T::test('Token 检测：正常 / 无效 / 权限不足 / 限流', function (): void {
    // 正常
    [$app, $fake] = makeEnv();
    $fake->addStarred('a/one');
    $ok = $app->client->testToken();
    T::same('ok', $ok['state'], '正常状态');
    T::same(true, $ok['ok'], '应返回成功');

    // 无效 token
    [$app2, $fake2] = makeEnv();
    $fake2->starredFailure = ['status' => 401, 'body' => json_encode(['message' => 'Bad credentials'])];
    $invalid = $app2->client->testToken();
    T::same('invalid_token', $invalid['state'], '无效 token 状态');

    // 权限不足
    [$app3, $fake3] = makeEnv();
    $fake3->starredFailure = ['status' => 403, 'body' => json_encode(['message' => 'Resource not accessible by personal access token'])];
    $insufficient = $app3->client->testToken();
    T::same('insufficient_scope', $insufficient['state'], '权限不足状态');

    // 限流
    [$app4, $fake4] = makeEnv();
    $fake4->starredFailure = ['status' => 403, 'body' => json_encode(['message' => 'API rate limit exceeded for user ID 1'])];
    $limited = $app4->client->testToken();
    T::same('rate_limited', $limited['state'], '限流状态');

    // 未配置
    [$app5] = makeEnv(['github_token' => '']);
    $none = $app5->client->testToken();
    T::same('no_token', $none['state'], '未配置 token');
});

T::test('日志不会写入 Token 明文', function (): void {
    [$app, $fake, $storage] = makeEnv(['github_token' => 'ghp_secret_token_value_123']);
    seedRepo($app, 'log/test');
    $fake->setScenario('log/test', 404);
    $app->repos->checkOne('log/test');
    $app->log->info('测试日志', ['github_token' => 'ghp_secret_token_value_123', 'note' => 'x']);

    $logFile = dirname($storage) . '/logs/sync.log';
    $content = is_file($logFile) ? (string) file_get_contents($logFile) : '';
    T::ok(!str_contains($content, 'ghp_secret_token_value_123'), '日志中不得出现 Token 明文');
    T::ok(str_contains($content, '***'), '敏感字段应被脱敏');
});

/* ============================== 收尾 ============================== */

echo PHP_EOL . str_repeat('=', 64) . PHP_EOL;
printf("通过 %d 项，失败 %d 项%s", T::$passed, T::$failed, PHP_EOL);

if (T::$failed > 0) {
    echo PHP_EOL . "失败详情：" . PHP_EOL;
    foreach (T::$failures as $failure) {
        echo " - " . $failure . PHP_EOL;
    }
}

T::cleanup();

exit(T::$failed > 0 ? 1 : 0);
