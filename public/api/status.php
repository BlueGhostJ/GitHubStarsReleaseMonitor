<?php
declare(strict_types=1);

use App\Api;
use App\App;
use App\Support;

require_once __DIR__ . '/_common.php';

Api::handle(function (App $app): array {
    Api::guard('GET');

    $sync = $app->storage->read('sync');
    $stats = $app->repos->stats();
    $job = $sync['refresh_job'] ?? null;

    $jobPublic = null;
    if (is_array($job) && !($job['finished'] ?? false)) {
        $jobPublic = $app->refresh->publicJob($job);
    }

    return [
        'stats' => [
            'total_stars' => $stats['total_stars'],
            'with_release' => $stats['with_release'],
            'without_release' => $stats['without_release'],
            'latest_published_at' => $stats['latest_published_at'],
            'error_count' => $stats['error_count'],
        ],
        'refresh' => $app->refresh->publicSummary($sync),
        'job' => $jobPublic,
        'rate' => $sync['rate'] ?? null,
        'config' => $app->config->publicInfo(),
        'storage_warning' => $app->storage->lastWarning(),
        'server_time' => Support::iso(),
    ];
});
