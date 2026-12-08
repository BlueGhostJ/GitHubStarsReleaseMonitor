<?php
declare(strict_types=1);

namespace App;

/**
 * 通用工具方法：时间窗口（日历月）、ISO 时间、分页 Link 解析、文本截断、脱敏等。
 */
final class Support
{
    private const REPO_NAME_PATTERN = '/^[A-Za-z0-9._-]+\/[A-Za-z0-9._-]+$/';

    /** 当前时间（默认时区由配置指定）。 */
    public static function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('now');
    }

    /** 转为 GitHub 风格的 UTC ISO8601（2026-12-08T10:00:00Z）。 */
    public static function iso(?\DateTimeInterface $dt = null): string
    {
        $dt ??= new \DateTimeImmutable('now');
        return $dt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }

    public static function parseIso(?string $value): ?\DateTimeImmutable
    {
        if ($value === null || $value === '') {
            return null;
        }
        try {
            return new \DateTimeImmutable($value);
        } catch (\Throwable) {
            return null;
        }
    }

    public static function timestamp(?string $iso): ?int
    {
        $dt = self::parseIso($iso);
        return $dt?->getTimestamp();
    }

    /**
     * 距某个 ISO 时间过去了多少秒。无法解析时返回 null。
     */
    public static function secondsSince(?string $iso, ?\DateTimeImmutable $now = null): ?int
    {
        $ts = self::timestamp($iso);
        if ($ts === null) {
            return null;
        }
        $now ??= self::now();
        return $now->getTimestamp() - $ts;
    }

    /**
     * 按“日历月”回退（而不是固定天数），并对月末做安全收敛。
     * 例如 2026-03-31 回退 1 个月 => 2026-02-28。
     */
    public static function monthsAgo(\DateTimeImmutable $now, int $months): \DateTimeImmutable
    {
        $months = max(1, $months);

        $year   = (int) $now->format('Y');
        $month  = (int) $now->format('n');
        $day    = (int) $now->format('j');

        $totalMonths = $year * 12 + ($month - 1) - $months;
        $targetYear  = intdiv($totalMonths, 12);
        $targetMonth = $totalMonths % 12 + 1;
        if ($targetMonth < 1) {
            $targetMonth += 12;
            $targetYear--;
        }

        $maxDay = (int) (new \DateTimeImmutable(sprintf('%04d-%02d-01', $targetYear, $targetMonth)))
            ->format('t');
        $targetDay = min($day, $maxDay);

        return new \DateTimeImmutable(
            sprintf('%04d-%02d-%02d %s', $targetYear, $targetMonth, $targetDay, $now->format('H:i:s')),
            $now->getTimezone()
        );
    }

    /** 是否为合法的 owner/repo 格式（同时用于防止任意 URL 注入）。 */
    public static function isValidRepoName(string $name): bool
    {
        return strlen($name) <= 140 && preg_match(self::REPO_NAME_PATTERN, $name) === 1;
    }

    /** 从 GitHub Link 响应头中取出 rel="next" 的地址。 */
    public static function parseNextLink(?string $header): ?string
    {
        if ($header === null || $header === '') {
            return null;
        }
        if (preg_match_all('/<([^>]+)>\s*;\s*rel="?([^";,]+)"?/', $header, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                $rels = preg_split('/\s+/', trim($match[2])) ?: [];
                if (in_array('next', $rels, true)) {
                    return $match[1];
                }
            }
        }
        return null;
    }

    /**
     * 截断长文本，避免超大 Release body 拖垮页面。
     *
     * @return array{0:string,1:bool}
     */
    public static function truncate(?string $text, int $limit = 20000): array
    {
        $text = (string) $text;
        if ($limit <= 0 || self::charLength($text) <= $limit) {
            return [$text, false];
        }
        return [self::charSlice($text, $limit), true];
    }

    /**
     * 字符长度。优先 mbstring，否则用正则按 UTF-8 字符计数（mbstring 非必需扩展）。
     */
    public static function charLength(string $text): int
    {
        if (extension_loaded('mbstring')) {
            return (int) mb_strlen($text, 'UTF-8');
        }
        $count = preg_match_all('/./us', $text);
        return $count === false ? strlen($text) : (int) $count;
    }

    public static function charSlice(string $text, int $limit): string
    {
        if (extension_loaded('mbstring')) {
            return mb_substr($text, 0, $limit, 'UTF-8');
        }
        if (preg_match('/^.{0,' . $limit . '}/us', $text, $m) === 1) {
            return $m[0];
        }
        return substr($text, 0, $limit);
    }

    /** 日志 / 接口输出时遮蔽敏感信息（Token 绝不落盘、绝不外传）。 */
    public static function maskSecret(?string $value): string
    {
        $value = (string) $value;
        if ($value === '') {
            return '';
        }
        if (strlen($value) <= 8) {
            return '***';
        }
        return substr($value, 0, 4) . '***' . substr($value, -2);
    }

    public static function shortHash(string $value): string
    {
        return substr(hash('sha256', $value), 0, 12);
    }

    /** 安全地把字符串转成可输出的 HTML 文本。 */
    public static function h(?string $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
