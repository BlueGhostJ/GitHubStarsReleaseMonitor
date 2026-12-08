<?php
declare(strict_types=1);

use App\Api;
use App\App;

require_once __DIR__ . '/_common.php';

Api::handle(function (App $app): array {
    Api::guard('GET');

    $releases = $app->repos->releases();
    $stats = $app->repos->stats();

    return [
        'releases' => $releases,
        'stats' => [
            'total_stars' => $stats['total_stars'],
            'with_release' => $stats['with_release'],
            'without_release' => $stats['without_release'],
            'latest_published_at' => $stats['latest_published_at'],
            'error_count' => $stats['error_count'],
        ],
        'count' => count($releases),
    ];
});
