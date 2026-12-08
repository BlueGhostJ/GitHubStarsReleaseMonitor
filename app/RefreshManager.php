<?php
declare(strict_types=1);

namespace App;

/**
 * 全部刷新任务管理（分批执行，可在页面关闭后恢复）。
 *
 * 分层检查规则（决定“本次需要检查哪些仓库”）：
 *  1. 无记录 / 从未检查过                 -> 检查
 *  2. 最新 Release 在最近 N 个日历月内    -> 每次必查（忽略上次检查时间）
 *  3. 最新 Release 超过 N 个月            -> 距上次成功检查 >= 24h 或从未成功 -> 检查，否则跳过
 *  4. 从未发布过正式 Release              -> 首次必查；已成功确认且不足 24h -> 跳过
 */
final class RefreshManager
{
    /** 超过该秒数没有任何进展的任务视为已中断，允许重新开始。 */
    public const JOB_STALE_SECONDS = 900;

    public function __construct(
        private Config $config,
        private JsonStorage $storage,
        private RepositoryManager $repos,
        private GitHubClient $client,
        private Logger $log
    ) {
    }

    public function sync(): array
    {
        return $this->storage->read('sync');
    }

    public function currentJob(): ?array
    {
        $job = $this->sync()['refresh_job'] ?? null;
        return is_array($job) && !($job['finished'] ?? false) ? $job : null;
    }

    /**
     * 计算本次需要检查的仓库队列。
     *
     * @param array<string,array> $repos
     * @return array{queue:string[],skipped:string[],decisions:array<string,array{action:string,reason:string}>}
     */
    public function plan(array $repos, ?\DateTimeImmutable $now = null): array
    {
        $now = $now ?? Support::now();
        $months = $this->config->staleMonths();
        $interval = $this->config->oldRepoInterval();
        $cutoff = Support::monthsAgo($now, $months);
        $cutoffTs = $cutoff->getTimestamp();

        $queue = [];
        $skipped = [];
        $decisions = [];

        foreach ($repos as $fullName => $repo) {
            $fullName = (string) $fullName;
            $decision = $this->decide($repo, $now, $cutoffTs, $interval);
            $decisions[$fullName] = $decision;
            if ($decision['action'] === 'check') {
                $queue[] = $fullName;
            } else {
                $skipped[] = $fullName;
            }
        }

        sort($queue);
        sort($skipped);

        return ['queue' => $queue, 'skipped' => $skipped, 'decisions' => $decisions];
    }

    /**
     * @return array{action:string,reason:string}
     */
    public function decide(array $repo, \DateTimeImmutable $now, int $cutoffTs, int $interval): array
    {
        $lastChecked = $repo['last_checked_at'] ?? null;
        $lastCheckedTs = Support::timestamp(is_string($lastChecked) ? $lastChecked : null);

        $release = $repo['release'] ?? null;
        $publishedAt = is_array($release)
            ? ($release['published_at'] ?? $release['created_at'] ?? null)
            : null;
        $publishedTs = Support::timestamp(is_string($publishedAt) ? $publishedAt : null);

        // 规则 4：从未发布过正式 Release
        if ($publishedTs === null) {
            if ($lastCheckedTs === null) {
                return ['action' => 'check', 'reason' => 'never_checked'];
            }
            if ($now->getTimestamp() - $lastCheckedTs < $interval) {
                return ['action' => 'skip', 'reason' => 'checked_within_interval'];
            }
            return ['action' => 'check', 'reason' => 'recheck_due'];
        }

        // 规则 2：最近 N 个日历月内发布过 Release -> 每次全部刷新都必须检查
        if ($publishedTs >= $cutoffTs) {
            return ['action' => 'check', 'reason' => 'recent_release'];
        }

        // 规则 3：超过 N 个月没有新 Release -> 按 24 小时节流
        if ($lastCheckedTs === null) {
            return ['action' => 'check', 'reason' => 'never_checked'];
        }
        if ($now->getTimestamp() - $lastCheckedTs < $interval) {
            return ['action' => 'skip', 'reason' => 'checked_within_interval'];
        }
        return ['action' => 'check', 'reason' => 'stale_due'];
    }

    /**
     * 开始一次全部刷新：拉取 Star 列表 -> 对齐 -> 规划队列 -> 建立任务。
     */
    public function start(): array
    {
        if (!$this->storage->acquireRefreshLock()) {
            $job = $this->currentJob();
            return [
                'busy' => true,
                'job' => $job !== null ? $this->publicJob($job) : null,
                'message' => '已有刷新任务正在执行，请等待其完成',
            ];
        }

        try {
            $sync = $this->sync();
            $existing = $sync['refresh_job'] ?? null;

            if (is_array($existing) && !($existing['finished'] ?? false)) {
                $age = Support::secondsSince(
                    is_string($existing['updated_at'] ?? null) ? $existing['updated_at'] : ($existing['started_at'] ?? null)
                ) ?? 0;

                if ($age < self::JOB_STALE_SECONDS) {
                    return [
                        'busy' => true,
                        'job' => $this->publicJob($existing),
                        'message' => '已有刷新任务正在执行，请继续该任务或等待其完成',
                    ];
                }

                $this->log->warning('放弃中断的刷新任务', ['job' => $existing['id'] ?? null, 'age' => $age]);
            }

            // 标记任务开始（同时清空旧任务）
            $this->storage->transaction('sync', function (array $data): array {
                $data['refresh_started_at'] = Support::iso();
                $data['refresh_job'] = null;
                $data['last_full_refresh_status'] = 'running';
                $data['checked'] = 0;
                $data['skipped'] = 0;
                $data['failed'] = 0;
                $data['new_releases'] = 0;
                return $data;
            });

            $reconcile = $this->repos->syncStars();
            $allRepos = $this->repos->all();
            $plan = $this->plan($allRepos);
            $stats = $this->repos->stats();
            $now = Support::iso();

            if ($plan['queue'] === []) {
                $summary = $this->finalize(0, 0, 0, count($plan['skipped']), $stats, $now);
                return [
                    'busy' => false,
                    'done' => true,
                    'job' => null,
                    'plan' => [
                        'queue' => 0,
                        'skipped' => count($plan['skipped']),
                        'skip_reasons' => $this->reasonHistogram($plan),
                    ],
                    'reconcile' => $reconcile,
                    'summary' => $summary,
                    'message' => '所有仓库均在检查间隔内，本次无需请求 GitHub API',
                ];
            }

            $job = [
                'id' => bin2hex(random_bytes(8)),
                'started_at' => $now,
                'updated_at' => $now,
                'queue' => array_values($plan['queue']),
                'total' => count($plan['queue']),
                'checked' => 0,
                'skipped' => count($plan['skipped']),
                'failed' => 0,
                'new_releases' => 0,
                'paused' => false,
                'pause_until' => null,
                'pause_reason' => null,
                'finished' => false,
            ];

            $this->storage->transaction('sync', function (array $data) use ($job, $stats): array {
                $data['refresh_job'] = $job;
                $data['total_stars'] = $stats['total_stars'];
                $data['total_releases'] = $stats['with_release'];
                $data['skipped'] = $job['skipped'];
                $data['updated_at'] = Support::iso();
                return $data;
            });

            $this->log->info('开始全部刷新', [
                'job' => $job['id'],
                'queue' => $job['total'],
                'skipped' => $job['skipped'],
                'added_stars' => count($reconcile['added']),
                'removed_stars' => count($reconcile['removed']),
            ]);

            return [
                'busy' => false,
                'done' => false,
                'job' => $this->publicJob($job),
                'plan' => [
                    'queue' => count($plan['queue']),
                    'skipped' => count($plan['skipped']),
                    'skip_reasons' => $this->reasonHistogram($plan),
                ],
                'reconcile' => $reconcile,
            ];
        } catch (\Throwable $e) {
            $this->storage->transaction('sync', function (array $data): array {
                $data['refresh_job'] = null;
                $data['refresh_started_at'] = null;
                $data['last_full_refresh_status'] = 'failed';
                $data['updated_at'] = Support::iso();
                return $data;
            });

            $this->log->error('全部刷新启动失败', ['message' => $e->getMessage()]);

            throw $e;
        } finally {
            $this->storage->releaseRefreshLock();
        }
    }

    /**
     * 处理一批仓库。返回进度，浏览器循环调用直到 done。
     */
    public function batch(string $jobId): array
    {
        $sync = $this->sync();
        $job = $sync['refresh_job'] ?? null;

        if (!is_array($job) || ($job['id'] ?? '') !== $jobId) {
            return [
                'done' => true,
                'paused' => false,
                'job' => null,
                'message' => '任务不存在或已完成',
                'summary' => $this->publicSummary($sync),
            ];
        }

        // 限流暂停中
        $pauseUntilTs = Support::timestamp(is_string($job['pause_until'] ?? null) ? $job['pause_until'] : null);
        if ($pauseUntilTs !== null && $pauseUntilTs > time()) {
            return [
                'done' => false,
                'paused' => true,
                'halt_reason' => (string) ($job['pause_reason'] ?? 'rate_limited'),
                'retry_after' => $pauseUntilTs - time(),
                'job' => $this->publicJob($job),
                'batch' => ['processed' => 0, 'results' => []],
            ];
        }

        $batchSize = $this->config->batchSize();
        $queue = is_array($job['queue'] ?? null) ? $job['queue'] : [];
        $chunk = array_slice($queue, 0, $batchSize);

        $results = [];
        $haltReason = null;
        $retryAfter = null;

        foreach ($chunk as $fullName) {
            $fullName = (string) $fullName;
            $result = $this->processOne($jobId, $fullName);
            $results[] = $result;

            if (!empty($result['abort'])) {
                $haltReason = $result['abort_reason'];
                $retryAfter = $result['retry_after'];
                break;
            }
        }

        $sync = $this->sync();
        $job = $sync['refresh_job'] ?? null;

        if (!is_array($job) || ($job['id'] ?? '') !== $jobId) {
            // 任务在批处理期间被结束（例如另一个进程完成）
            return [
                'done' => true,
                'paused' => false,
                'job' => null,
                'batch' => ['processed' => count($results), 'results' => $results],
                'summary' => $this->publicSummary($sync),
            ];
        }

        $done = ($job['queue'] ?? []) === [];
        if ($done) {
            $summary = $this->finalize(
                (int) $job['checked'],
                (int) $job['failed'],
                (int) $job['new_releases'],
                (int) $job['skipped'],
                $this->repos->stats(),
                Support::iso()
            );

            return [
                'done' => true,
                'paused' => false,
                'job' => null,
                'batch' => ['processed' => count($results), 'results' => $results],
                'summary' => $summary,
            ];
        }

        if ($haltReason !== null) {
            $pauseUntil = $haltReason === 'rate_limited'
                ? Support::iso(new \DateTimeImmutable('+' . max(30, (int) $retryAfter) . ' seconds'))
                : null;
            $job = $this->setPause($jobId, $haltReason, $pauseUntil);

            return [
                'done' => false,
                'paused' => true,
                'halt_reason' => $haltReason,
                'retry_after' => $haltReason === 'rate_limited' ? max(30, (int) $retryAfter) : null,
                'job' => $job !== null ? $this->publicJob($job) : null,
                'batch' => ['processed' => count($results), 'results' => $results],
            ];
        }

        return [
            'done' => false,
            'paused' => false,
            'job' => $this->publicJob($job),
            'batch' => ['processed' => count($results), 'results' => $results],
        ];
    }

    /**
     * 检查单个仓库并从队列中移除、累计计数。异常不外抛，转为失败结果。
     */
    private function processOne(string $jobId, string $fullName): array
    {
        $abort = false;
        $abortReason = null;
        $retryAfter = null;
        $status = 'error';
        $message = '';
        $newRelease = false;
        $tag = null;
        $httpStatus = 0;

        try {
            $result = $this->repos->checkOne($fullName);
            $outcome = $result['outcome'];
            $status = (string) $outcome['outcome'];
            $message = (string) $outcome['message'];
            $newRelease = (bool) $outcome['new_release'];
            $tag = $outcome['release']['tag_name'] ?? null;
            $httpStatus = (int) $outcome['http_status'];
            $abort = (bool) $outcome['abort'];
            if ($abort) {
                $abortReason = $status;
                $retryAfter = $outcome['retry_after'];
            }
        } catch (AppException $e) {
            $status = 'error';
            $message = $e->getMessage();
            if ($e->kind() === 'not_found') {
                $status = 'skipped';
                $message = '仓库已不在 Star 列表中';
            }
        } catch (\Throwable $e) {
            $status = 'error';
            $message = '检查异常：' . $e->getMessage();
            $this->log->error('检查仓库异常', ['repo' => $fullName, 'message' => $e->getMessage()]);
        }

        $failed = in_array($status, ['error', 'forbidden', 'rate_limited', 'auth_error'], true) ? 1 : 0;
        // 「成功完成检查」包括：拿到 Release、确认未变化、确认没有正式 Release
        $checked = in_array($status, ['updated', 'unchanged', 'no_release'], true) ? 1 : 0;
        $noRelease = $status === 'no_release' ? 1 : 0;

        $job = null;
        $this->storage->transaction('sync', function (array $data) use ($jobId, $fullName, $failed, $checked, $newRelease, &$job): ?array {
            $current = $data['refresh_job'] ?? null;
            if (!is_array($current) || ($current['id'] ?? '') !== $jobId) {
                return null;
            }

            $current['queue'] = array_values(array_filter(
                is_array($current['queue'] ?? null) ? $current['queue'] : [],
                static fn ($item) => (string) $item !== $fullName
            ));
            $current['checked'] = (int) $current['checked'] + $checked;
            $current['failed'] = (int) $current['failed'] + $failed;
            $current['new_releases'] = (int) $current['new_releases'] + ($newRelease ? 1 : 0);
            $current['updated_at'] = Support::iso();

            $data['refresh_job'] = $current;
            $data['checked'] = $current['checked'];
            $data['failed'] = $current['failed'];
            $data['new_releases'] = $current['new_releases'];
            $data['rate'] = $this->client->rateState();

            $job = $current;

            return $data;
        });

        return [
            'repo' => $fullName,
            'status' => $status,
            'message' => $message,
            'new_release' => $newRelease,
            'tag' => $tag,
            'http_status' => $httpStatus,
            'no_release' => (bool) $noRelease,
            'abort' => $abort,
            'abort_reason' => $abortReason,
            'retry_after' => $retryAfter,
            'job' => $job,
        ];
    }

    private function setPause(string $jobId, string $reason, ?string $pauseUntil): ?array
    {
        $job = null;
        $this->storage->transaction('sync', function (array $data) use ($jobId, $reason, $pauseUntil, &$job): ?array {
            $current = $data['refresh_job'] ?? null;
            if (!is_array($current) || ($current['id'] ?? '') !== $jobId) {
                return null;
            }
            $current['paused'] = true;
            $current['pause_reason'] = $reason;
            $current['pause_until'] = $pauseUntil;
            $current['updated_at'] = Support::iso();
            $data['refresh_job'] = $current;
            $job = $current;
            return $data;
        });

        return $job;
    }

    /**
     * 任务完成：写入全局刷新时间与统计。
     */
    private function finalize(int $checked, int $failed, int $newReleases, int $skipped, array $stats, string $finishedAt): array
    {
        $status = 'success';
        if ($failed > 0) {
            $status = ($checked > 0 || $newReleases > 0) ? 'partial' : 'failed';
        }

        $summary = [];

        $this->storage->transaction('sync', function (array $data) use ($checked, $failed, $newReleases, $skipped, $stats, $finishedAt, $status, &$summary): array {
            $data['last_full_refresh_at'] = $finishedAt;
            $data['last_full_refresh_status'] = $status;
            $data['checked'] = $checked;
            $data['skipped'] = $skipped;
            $data['failed'] = $failed;
            $data['new_releases'] = $newReleases;
            $data['total_stars'] = $stats['total_stars'];
            $data['total_releases'] = $stats['with_release'];
            $data['refresh_job'] = null;
            $data['refresh_started_at'] = null;
            $data['updated_at'] = Support::iso();

            $summary = [
                'last_full_refresh_at' => $finishedAt,
                'last_full_refresh_status' => $status,
                'checked' => $checked,
                'skipped' => $skipped,
                'failed' => $failed,
                'new_releases' => $newReleases,
                'total_stars' => $stats['total_stars'],
                'total_releases' => $stats['with_release'],
            ];

            return $data;
        });

        $this->log->info('全部刷新完成', $summary);

        return $summary;
    }

    public function publicSummary(array $sync): array
    {
        return [
            'last_full_refresh_at' => $sync['last_full_refresh_at'] ?? null,
            'last_full_refresh_status' => $sync['last_full_refresh_status'] ?? 'never',
            'checked' => (int) ($sync['checked'] ?? 0),
            'skipped' => (int) ($sync['skipped'] ?? 0),
            'failed' => (int) ($sync['failed'] ?? 0),
            'new_releases' => (int) ($sync['new_releases'] ?? 0),
            'total_stars' => (int) ($sync['total_stars'] ?? 0),
            'total_releases' => (int) ($sync['total_releases'] ?? 0),
        ];
    }

    public function publicJob(array $job): array
    {
        $queue = is_array($job['queue'] ?? null) ? $job['queue'] : [];

        return [
            'id' => (string) ($job['id'] ?? ''),
            'started_at' => $job['started_at'] ?? null,
            'updated_at' => $job['updated_at'] ?? null,
            'total' => (int) ($job['total'] ?? 0),
            'remaining' => count($queue),
            'processed' => max(0, (int) ($job['total'] ?? 0) - count($queue)),
            'checked' => (int) ($job['checked'] ?? 0),
            'skipped' => (int) ($job['skipped'] ?? 0),
            'failed' => (int) ($job['failed'] ?? 0),
            'new_releases' => (int) ($job['new_releases'] ?? 0),
            'paused' => (bool) ($job['paused'] ?? false),
            'pause_reason' => $job['pause_reason'] ?? null,
            'pause_until' => $job['pause_until'] ?? null,
            'finished' => (bool) ($job['finished'] ?? false),
        ];
    }

    private function reasonHistogram(array $plan): array
    {
        $reasons = [];
        foreach ($plan['skipped'] as $name) {
            $reason = $plan['decisions'][$name]['reason'] ?? 'unknown';
            $reasons[$reason] = ($reasons[$reason] ?? 0) + 1;
        }
        return $reasons;
    }
}
