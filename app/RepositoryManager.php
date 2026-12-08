<?php
declare(strict_types=1);

namespace App;

/**
 * Star 仓库清单与 Release 数据的读写管理者。
 *
 * 所有写操作都通过 JsonStorage::transaction()（flock + 原子替换）完成，
 * 网络请求永远不在持有文件锁的情况下进行。
 */
final class RepositoryManager
{
    public function __construct(
        private JsonStorage $storage,
        private GitHubClient $client,
        private ReleaseChecker $checker,
        private Logger $log
    ) {
    }

    /** @return array<string,array> */
    public function all(): array
    {
        return $this->storage->read('repos');
    }

    public function find(string $fullName): ?array
    {
        $repos = $this->all();
        return $repos[$fullName] ?? null;
    }

    public function stats(): array
    {
        $repos = $this->all();
        $withRelease = 0;
        $latest = null;
        $errors = 0;

        foreach ($repos as $repo) {
            $release = $repo['release'] ?? null;
            if (is_array($release) && !empty($release['tag_name'])) {
                $withRelease++;
                $published = $release['published_at'] ?? $release['created_at'] ?? null;
                if (is_string($published) && ($latest === null || strcmp($published, $latest) > 0)) {
                    $latest = $published;
                }
            }
            if (in_array($repo['check_status'] ?? '', ['error', 'forbidden', 'rate_limited'], true)) {
                $errors++;
            }
        }

        return [
            'total_stars' => count($repos),
            'with_release' => $withRelease,
            'without_release' => count($repos) - $withRelease,
            'latest_published_at' => $latest,
            'error_count' => $errors,
        ];
    }

    /**
     * 从 GitHub 重新拉取完整 Star 列表，并与 repos.json 对齐：
     *  - 新增 Star：创建记录（release=null，last_checked_at=null，等待检查）
     *  - 取消 Star：删除记录
     *  - 其余：更新元信息，保留既有 Release / ETag / 检查时间
     *
     * @return array{added:string[],removed:string[],total:int}
     */
    public function syncStars(): array
    {
        $starred = $this->client->getAllStarred();

        $starredMap = [];
        foreach ($starred as $repo) {
            $starredMap[$repo['full_name']] = $repo;
        }

        $summary = ['added' => [], 'removed' => [], 'total' => 0];

        $this->storage->transaction('repos', function (array $repos) use ($starredMap, &$summary): array {
            $now = Support::iso();

            foreach ($starredMap as $fullName => $repo) {
                if (!isset($repos[$fullName]) || !is_array($repos[$fullName])) {
                    $repos[$fullName] = [
                        'id' => $repo['id'],
                        'full_name' => $fullName,
                        'html_url' => $repo['html_url'],
                        'private' => (bool) $repo['private'],
                        'description' => $repo['description'],
                        'release' => null,
                        'etag' => null,
                        'last_checked_at' => null,
                        'last_attempt_at' => null,
                        'check_status' => 'pending',
                        'last_error' => null,
                        'last_http_status' => null,
                        'discovered_at' => $now,
                    ];
                    $summary['added'][] = $fullName;
                    continue;
                }

                $repos[$fullName]['id'] = $repo['id'] ?? $repos[$fullName]['id'];
                $repos[$fullName]['full_name'] = $fullName;
                $repos[$fullName]['html_url'] = $repo['html_url'] ?: ($repos[$fullName]['html_url'] ?? 'https://github.com/' . $fullName);
                $repos[$fullName]['private'] = (bool) $repo['private'];
                $repos[$fullName]['description'] = $repo['description'] ?? ($repos[$fullName]['description'] ?? null);
            }

            foreach (array_keys($repos) as $fullName) {
                if (!isset($starredMap[$fullName])) {
                    unset($repos[$fullName]);
                    $summary['removed'][] = $fullName;
                }
            }

            ksort($repos);
            $summary['total'] = count($repos);

            return $repos;
        });

        if ($summary['added'] !== [] || $summary['removed'] !== []) {
            $this->log->info('同步 Star 列表', [
                'added' => count($summary['added']),
                'removed' => count($summary['removed']),
                'added_repos' => array_slice($summary['added'], 0, 20),
                'removed_repos' => array_slice($summary['removed'], 0, 20),
                'total' => $summary['total'],
            ]);
        }

        return $summary;
    }

    /**
     * 检查单个仓库并落盘。网络请求在文件锁之外执行。
     */
    public function checkOne(string $fullName): array
    {
        if (!Support::isValidRepoName($fullName)) {
            throw new AppException('invalid_input', '仓库名称格式非法');
        }

        $repo = $this->find($fullName);
        if ($repo === null) {
            throw new AppException('not_found', '该仓库不在当前 Star 列表中：' . $fullName);
        }

        $started = microtime(true);
        $outcome = $this->checker->check($repo);
        $record = $this->applyOutcome($fullName, $outcome);

        $this->log->info('检查仓库', [
            'repo' => $fullName,
            'outcome' => $outcome['outcome'],
            'http' => $outcome['http_status'],
            'tag' => $outcome['release']['tag_name'] ?? null,
            'new_release' => $outcome['new_release'],
            'ms' => (int) round((microtime(true) - $started) * 1000),
        ]);

        return [
            'repo' => $fullName,
            'outcome' => $outcome,
            'record' => $record,
            'presented' => $record !== null ? $this->presentOne($fullName, $record) : null,
        ];
    }

    /**
     * 把检查结果合并进 repos.json（保留失败时的旧 Release 数据）。
     */
    public function applyOutcome(string $fullName, array $outcome): ?array
    {
        $now = Support::iso();
        $saved = null;

        $this->storage->transaction('repos', function (array $repos) use ($fullName, $outcome, $now, &$saved): ?array {
            if (!isset($repos[$fullName]) || !is_array($repos[$fullName])) {
                // 该仓库在检查过程中被取消 Star，直接忽略
                return null;
            }

            $repo = $repos[$fullName];
            $repo['last_attempt_at'] = $now;
            $repo['last_http_status'] = (int) $outcome['http_status'];
            $repo['check_status'] = $this->mapStatus($outcome['outcome']);
            $repo['last_error'] = $outcome['error'];

            if (isset($outcome['rate']['remaining']) && $outcome['rate']['remaining'] !== null) {
                $repo['rate_remaining'] = (int) $outcome['rate']['remaining'];
            }

            switch ($outcome['release_action']) {
                case 'set':
                    $repo['release'] = $outcome['release'];
                    $repo['etag'] = $outcome['etag'];
                    $repo['last_checked_at'] = $now;
                    $repo['last_error'] = null;
                    break;

                case 'clear':
                    $repo['release'] = null;
                    $repo['etag'] = null;
                    $repo['last_checked_at'] = $now;
                    $repo['last_error'] = null;
                    break;

                case 'keep_checked':
                    // HTTP 304：数据未变，只更新检查时间
                    if (!empty($outcome['etag'])) {
                        $repo['etag'] = $outcome['etag'];
                    }
                    $repo['last_checked_at'] = $now;
                    $repo['last_error'] = null;
                    break;

                default:
                    // keep：失败，保留旧 release / etag / last_checked_at
                    break;
            }

            $repo['full_name'] = $fullName;
            $repos[$fullName] = $repo;
            $saved = $repo;

            return $repos;
        });

        return $saved;
    }

    private function mapStatus(string $outcome): string
    {
        return match ($outcome) {
            'updated', 'unchanged' => 'success',
            'no_release' => 'no_release',
            'forbidden' => 'forbidden',
            'rate_limited' => 'rate_limited',
            'auth_error' => 'error',
            default => 'error',
        };
    }

    /**
     * 输出给浏览器的单条 Release 视图（用于列表与“检查此项目”的局部更新）。
     */
    public function presentOne(string $fullName, array $repo): ?array
    {
        $release = $repo['release'] ?? null;
        if (!is_array($release) || empty($release['tag_name'])) {
            return null;
        }

        [$body, $truncated] = Support::truncate((string) ($release['body'] ?? ''), 20000);

        return [
            'repo' => $fullName,
            'private' => (bool) ($repo['private'] ?? false),
            'repo_url' => (string) ($repo['html_url'] ?? 'https://github.com/' . $fullName),
            'release_id' => (int) ($release['id'] ?? 0),
            'tag_name' => (string) ($release['tag_name'] ?? ''),
            'name' => (string) ($release['name'] ?? ''),
            'published_at' => $release['published_at'] ?? $release['created_at'] ?? null,
            'created_at' => $release['created_at'] ?? null,
            'body' => $body,
            'body_truncated' => $truncated,
            'release_url' => (string) ($release['html_url'] ?? ''),
            'last_checked_at' => $repo['last_checked_at'] ?? null,
            'last_attempt_at' => $repo['last_attempt_at'] ?? null,
            'check_status' => (string) ($repo['check_status'] ?? 'unknown'),
            'last_error' => $repo['last_error'] ?? null,
        ];
    }

    /**
     * 全部有正式 Release 的仓库，按 published_at 倒序。
     *
     * @return array<int,array>
     */
    public function releases(): array
    {
        $list = [];
        foreach ($this->all() as $fullName => $repo) {
            $presented = $this->presentOne((string) $fullName, $repo);
            if ($presented !== null) {
                $list[] = $presented;
            }
        }

        usort($list, static function (array $a, array $b): int {
            $ta = Support::timestamp($a['published_at']) ?? 0;
            $tb = Support::timestamp($b['published_at']) ?? 0;
            if ($ta === $tb) {
                return strcmp($a['repo'], $b['repo']);
            }
            return $tb <=> $ta;
        });

        return $list;
    }
}
