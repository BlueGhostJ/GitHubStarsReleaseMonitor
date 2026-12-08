<?php
declare(strict_types=1);

/**
 * 所有 API 入口的公共引导：加载应用、启动会话（CSRF 需要）、安全响应头。
 */

require_once __DIR__ . '/../../app/bootstrap.php';

\App\Security::boot();
