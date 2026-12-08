<?php
declare(strict_types=1);

namespace App;

/**
 * 应用统一异常。
 * $kind 用于向接口层映射 HTTP 状态码与错误类型。
 */
class AppException extends \RuntimeException
{
    public function __construct(
        private string $kind,
        string $message,
        private int $httpStatus = 0,
        private ?int $retryAfter = null
    ) {
        parent::__construct($message);
    }

    public function kind(): string
    {
        return $this->kind;
    }

    public function httpStatus(): int
    {
        return $this->httpStatus;
    }

    public function retryAfter(): ?int
    {
        return $this->retryAfter;
    }
}

/** GitHub API 相关异常（网络、认证、限流、权限等）。 */
class GitHubException extends AppException
{
}

/** 本地 JSON 存储异常（读写失败、文件损坏等）。 */
class StorageException extends AppException
{
}

/** 安全相关异常（CSRF、认证失败）。 */
class SecurityException extends AppException
{
}
