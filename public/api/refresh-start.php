<?php
declare(strict_types=1);

use App\Api;
use App\App;

require_once __DIR__ . '/_common.php';

Api::handle(function (App $app): array {
    Api::guard('POST', true);

    if (!$app->config->hasToken()) {
        throw new \App\AppException('config_error', '尚未配置 GitHub Token，请编辑 config.local.php 后重试');
    }

    return $app->refresh->start();
});
