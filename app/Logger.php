<?php
declare(strict_types=1);

namespace App;

/**
 * 简单文件日志（logs/sync.log）。
 * 写入内容会做敏感字段脱敏，Token 绝不会进入日志。
 */
final class Logger
{
    private const MAX_BYTES = 2 * 1024 * 1024;
    private const SENSITIVE_KEYS = ['github_token', 'token', 'authorization', 'password', 'password_hash', 'secret'];

    public function __construct(private string $dir)
    {
    }

    public function log(string $level, string $message, array $context = []): void
    {
        $this->ensureDir();
        $file = $this->dir . '/sync.log';

        $line = sprintf(
            '[%s] %s: %s',
            (new \DateTimeImmutable('now'))->format('Y-m-d H:i:s'),
            strtoupper($level),
            $message
        );

        if ($context !== []) {
            $line .= ' ' . json_encode(
                $this->sanitize($context),
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR
            );
        }

        $line .= PHP_EOL;

        $this->rotateIfNeeded($file);
        @file_put_contents($file, $line, FILE_APPEND | LOCK_EX);
    }

    public function info(string $message, array $context = []): void
    {
        $this->log('info', $message, $context);
    }

    public function warning(string $message, array $context = []): void
    {
        $this->log('warning', $message, $context);
    }

    public function error(string $message, array $context = []): void
    {
        $this->log('error', $message, $context);
    }

    private function ensureDir(): void
    {
        if (is_dir($this->dir)) {
            return;
        }
        if (!@mkdir($this->dir, 0775, true) && !is_dir($this->dir)) {
            // 日志目录不可写不应中断主流程
            return;
        }
    }

    private function rotateIfNeeded(string $file): void
    {
        if (!is_file($file)) {
            return;
        }
        if ((int) @filesize($file) < self::MAX_BYTES) {
            return;
        }
        @rename($file, $file . '.1');
    }

    private function sanitize(array $context): array
    {
        $clean = [];
        foreach ($context as $key => $value) {
            if (is_string($key) && in_array(strtolower($key), self::SENSITIVE_KEYS, true)) {
                $clean[$key] = '***';
                continue;
            }
            if (is_array($value)) {
                $clean[$key] = $this->sanitize($value);
                continue;
            }
            if (is_string($value) && strlen($value) > 500) {
                $clean[$key] = Support::charSlice($value, 500) . '…';
                continue;
            }
            $clean[$key] = $value;
        }
        return $clean;
    }
}
