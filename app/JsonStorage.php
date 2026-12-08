<?php
declare(strict_types=1);

namespace App;

/**
 * JSON 文件存储。
 *
 * 关键保证：
 *  1. 所有“读-改-写”都通过 flock 排他锁串行化，避免并发覆盖。
 *  2. 写入先落临时文件，flush/fsync 后 rename() 原子替换，避免半截文件。
 *  3. 解析失败时不覆盖原文件：先备份到 storage/backup/，repos.json 直接报错；
 *     sync.json 属于可再生状态，备份后重置并记录告警，保证页面仍可用。
 */
final class JsonStorage
{
    private const APP_LOCK = '.app.lock';
    private const REFRESH_LOCK = 'refresh.lock';

    private ?string $warning = null;
    private static int $txDepth = 0;

    public function __construct(private string $dir)
    {
        if (!is_dir($this->dir)) {
            if (!@mkdir($this->dir, 0775, true) && !is_dir($this->dir)) {
                throw new StorageException('storage_error', '无法创建数据目录：' . $this->dir);
            }
        }
        if (!is_writable($this->dir)) {
            throw new StorageException('storage_error', '数据目录不可写：' . $this->dir);
        }
    }

    public function dir(): string
    {
        return $this->dir;
    }

    public function defaults(string $name): array
    {
        return match ($name) {
            'repos' => [],
            'sync' => [
                'last_full_refresh_at' => null,
                'last_full_refresh_status' => 'never',
                'total_stars' => 0,
                'total_releases' => 0,
                'checked' => 0,
                'skipped' => 0,
                'failed' => 0,
                'new_releases' => 0,
                'refresh_started_at' => null,
                'refresh_job' => null,
                'rate' => null,
                'updated_at' => null,
            ],
            default => [],
        };
    }

    public function path(string $name): string
    {
        return $this->dir . '/' . $name . '.json';
    }

    public function lastWarning(): ?string
    {
        return $this->warning;
    }

    public function read(string $name): array
    {
        $path = $this->path($name);
        if (!is_file($path)) {
            return $this->defaults($name);
        }

        $raw = @file_get_contents($path);
        if ($raw === false) {
            throw new StorageException('storage_error', '读取 ' . $name . '.json 失败，请检查文件权限');
        }
        if (trim($raw) === '') {
            return $this->defaults($name);
        }

        $data = json_decode($raw, true);
        if (!is_array($data)) {
            $backup = $this->backupCorrupt($name, $raw);
            $message = $name . '.json 内容损坏（JSON 解析失败），原文件已备份至 ' . $backup;

            if ($name === 'sync') {
                // sync.json 只是刷新任务状态，可安全重置
                $this->warning = $message . '。已临时重置为初始状态。';
                return $this->defaults($name);
            }

            throw new StorageException('storage_error', $message . '。为避免覆盖原始数据，系统已停止写入，请手动修复或删除该文件后重试。');
        }

        return $data;
    }

    public function write(string $name, array $data): void
    {
        $path = $this->path($name);
        $json = json_encode(
            $data,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        );
        if ($json === false) {
            throw new StorageException('storage_error', '编码 ' . $name . '.json 失败：' . json_last_error_msg());
        }

        $tmp = $path . '.' . getmypid() . '.' . bin2hex(random_bytes(4)) . '.tmp';
        $handle = @fopen($tmp, 'wb');
        if ($handle === false) {
            throw new StorageException('storage_error', '无法创建临时文件：' . $tmp);
        }

        $written = fwrite($handle, $json);
        if ($written === false || $written !== strlen($json)) {
            fclose($handle);
            @unlink($tmp);
            throw new StorageException('storage_error', '写入临时文件失败：' . $tmp);
        }
        fflush($handle);
        if (function_exists('fsync')) {
            @fsync($handle);
        }
        fclose($handle);

        if (!@rename($tmp, $path)) {
            @unlink($tmp);
            throw new StorageException('storage_error', '原子替换 ' . $name . '.json 失败');
        }
        @chmod($path, 0664);
    }

    /**
     * 排他锁（跨进程）。$blocking=false 时拿不到锁返回 null。
     *
     * @return resource|null
     */
    public function acquireLock(string $file = self::APP_LOCK, bool $blocking = true)
    {
        $path = $this->dir . '/' . $file;
        $handle = @fopen($path, 'c');
        if ($handle === false) {
            throw new StorageException('storage_error', '无法创建锁文件：' . $path);
        }

        $wouldBlock = 0;
        $flags = LOCK_EX | ($blocking ? 0 : LOCK_NB);
        if (!flock($handle, $flags, $wouldBlock)) {
            fclose($handle);
            if (!$blocking) {
                return null;
            }
            throw new StorageException('storage_error', '获取文件锁失败：' . $path);
        }

        return $handle;
    }

    /** @param resource|null $handle */
    public function releaseLock($handle): void
    {
        if (is_resource($handle)) {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    public function acquireRefreshLock(): bool
    {
        $handle = $this->acquireLock(self::REFRESH_LOCK, false);
        if ($handle === null) {
            return false;
        }
        $this->refreshLockHandle = $handle;
        return true;
    }

    /** @var resource|null */
    private $refreshLockHandle = null;

    public function releaseRefreshLock(): void
    {
        $this->releaseLock($this->refreshLockHandle);
        $this->refreshLockHandle = null;
    }

    /**
     * 原子事务：加锁 -> 读取 -> $mutator 返回新数据 -> 写入。
     *
     * @param callable(array):?array $mutator 返回 null 表示无需写入
     */
    public function transaction(string $name, callable $mutator): array
    {
        if (self::$txDepth > 0) {
            throw new StorageException('storage_error', '检测到嵌套事务，可能导致死锁：' . $name);
        }

        $handle = $this->acquireLock();
        self::$txDepth++;
        try {
            $data = $this->read($name);
            $result = $mutator($data);
            if (is_array($result)) {
                $this->write($name, $result);
                return $result;
            }
            return $data;
        } finally {
            self::$txDepth--;
            $this->releaseLock($handle);
        }
    }

    private function backupCorrupt(string $name, string $raw): string
    {
        $backupDir = $this->dir . '/backup';
        if (!is_dir($backupDir)) {
            @mkdir($backupDir, 0775, true);
        }
        $target = sprintf('%s/%s.corrupt.%s.json', $backupDir, $name, (new \DateTimeImmutable('now'))->format('Ymd-His'));
        @file_put_contents($target, $raw, LOCK_EX);
        return str_replace(APP_ROOT, '', $target);
    }
}
