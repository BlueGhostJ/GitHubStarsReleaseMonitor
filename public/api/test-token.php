<?php
declare(strict_types=1);

use App\Api;
use App\App;

require_once __DIR__ . '/_common.php';

Api::handle(function (App $app): array {
    Api::guard('POST', true);

    $result = $app->client->testToken();

    // 把最近一次限流信息记录到 sync.json，供页面展示
    if (!empty($result['rate'])) {
        $app->storage->transaction('sync', function (array $data) use ($result): array {
            $data['rate'] = $result['rate'];
            return $data;
        });
    }

    return $result;
});
