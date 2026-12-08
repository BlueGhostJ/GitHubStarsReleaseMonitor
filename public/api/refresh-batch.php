<?php
declare(strict_types=1);

use App\Api;
use App\App;

require_once __DIR__ . '/_common.php';

Api::handle(function (App $app): array {
    Api::guard('POST', true);

    $input = Api::input();
    $jobId = isset($input['job_id']) && is_string($input['job_id']) ? trim($input['job_id']) : '';

    if ($jobId === '' || preg_match('/^[a-f0-9]{8,32}$/', $jobId) !== 1) {
        throw new \App\AppException('invalid_input', 'job_id 缺失或格式非法');
    }

    return $app->refresh->batch($jobId);
});
