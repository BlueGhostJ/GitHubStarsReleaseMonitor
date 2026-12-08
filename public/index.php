<?php
declare(strict_types=1);

use App\App;
use App\Security;
use App\Support;

require_once __DIR__ . '/../app/bootstrap.php';

Security::boot();

try {
    $app = App::get();
} catch (\Throwable $e) {
    http_response_code(500);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html lang="zh-CN"><meta charset="utf-8"><title>初始化失败</title>';
    echo '<div style="font-family:system-ui;padding:40px;max-width:720px;margin:0 auto">';
    echo '<h2>应用初始化失败</h2><p style="color:#b02a37">' . Support::h($e->getMessage()) . '</p>';
    echo '<p style="color:#666">请检查 config.local.php、storage/ 与 logs/ 目录权限。</p></div></html>';
    exit;
}

if (!Security::requirePage($app->config)) {
    exit;
}

$csrf = Security::csrfToken();
$hasToken = $app->config->hasToken();
$authEnabled = $app->config->authEnabled();
$timezone = (string) $app->config->get('timezone', 'UTC');
?>
<!doctype html>
<html lang="zh-CN">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="<?= Support::h($csrf) ?>">
    <meta name="color-scheme" content="light dark">
    <title>GitHub Star Release Monitor</title>
    <link rel="icon" href="data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 100 100'%3E%3Ctext y='.9em' font-size='90'%3E%E2%AD%90%3C/text%3E%3C/svg%3E">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet"
          integrity="sha384-QWTKZyjpPEjISv5WaRU9OFeRpok6YctnYmDr5pNlyT2bRjXh0JMhjY6hW+ALEwIH" crossorigin="anonymous">
    <link href="assets/css/style.css" rel="stylesheet">
    <script>
        /* 首屏前确定主题，避免闪白：优先本地偏好，其次跟随系统 */
        (function () {
            try {
                var pref = localStorage.getItem('gsrm-theme') || 'auto';
                var dark = pref === 'dark'
                    || (pref === 'auto' && window.matchMedia('(prefers-color-scheme: dark)').matches);
                var root = document.documentElement;
                root.dataset.theme = dark ? 'dark' : 'light';
                root.dataset.bsTheme = dark ? 'dark' : 'light';
                root.dataset.themePref = pref;
                root.style.colorScheme = dark ? 'dark' : 'light';
            } catch (e) { /* 忽略隐私模式下的 localStorage 异常 */ }
        })();
    </script>
</head>
<body>
<div class="app-shell">

    <header class="app-header">
        <div class="container-xxl">
            <div class="d-flex align-items-start justify-content-between flex-wrap gap-3">
                <div class="brand">
                    <div class="brand-mark" aria-hidden="true">★</div>
                    <div>
                        <h1 class="brand-title">GitHub Star Release Monitor</h1>
                        <p class="brand-sub">汇总你 Star 的全部仓库的最新正式 Release</p>
                    </div>
                </div>
                <div class="d-flex align-items-center gap-2 header-actions">
                    <div class="dropdown">
                        <button type="button" class="btn btn-outline-secondary btn-sm dropdown-toggle theme-toggle"
                                id="btn-theme" data-bs-toggle="dropdown" aria-expanded="false"
                                aria-label="切换配色主题">
                            <span class="theme-icon" id="theme-icon" aria-hidden="true">
                                <svg viewBox="0 0 16 16" width="13" height="13">
                                    <circle cx="8" cy="8" r="6.1" fill="none" stroke="currentColor" stroke-width="1.4"/>
                                    <path d="M8 1.9a6.1 6.1 0 0 0 0 12.2z" fill="currentColor"/>
                                </svg>
                            </span>
                            <span class="theme-label" id="theme-label">跟随系统</span>
                        </button>
                        <ul class="dropdown-menu dropdown-menu-end theme-menu" aria-labelledby="btn-theme" id="theme-menu">
                            <li>
                                <button type="button" class="dropdown-item is-current" data-theme-choice="auto">
                                    <span class="theme-icon" aria-hidden="true">
                                        <svg viewBox="0 0 16 16" width="13" height="13">
                                            <circle cx="8" cy="8" r="6.1" fill="none" stroke="currentColor" stroke-width="1.4"/>
                                            <path d="M8 1.9a6.1 6.1 0 0 0 0 12.2z" fill="currentColor"/>
                                        </svg>
                                    </span>跟随系统
                                    <span class="check" aria-hidden="true">✓</span>
                                </button>
                            </li>
                            <li>
                                <button type="button" class="dropdown-item" data-theme-choice="light">
                                    <span class="theme-icon" aria-hidden="true">
                                        <svg viewBox="0 0 16 16" width="13" height="13">
                                            <circle cx="8" cy="8" r="3.1" fill="currentColor"/>
                                            <g stroke="currentColor" stroke-width="1.3" stroke-linecap="round">
                                                <path d="M8 1.1v1.9M8 13v1.9M1.1 8h1.9M13 8h1.9M3.1 3.1l1.3 1.3M11.6 11.6l1.3 1.3M12.9 3.1l-1.3 1.3M4.4 11.6l-1.3 1.3"/>
                                            </g>
                                        </svg>
                                    </span>浅色
                                    <span class="check" aria-hidden="true">✓</span>
                                </button>
                            </li>
                            <li>
                                <button type="button" class="dropdown-item" data-theme-choice="dark">
                                    <span class="theme-icon" aria-hidden="true">
                                        <svg viewBox="0 0 16 16" width="13" height="13">
                                            <path d="M13.6 9.7A6 6 0 1 1 6.3 2.4a4.9 4.9 0 0 0 7.3 7.3z" fill="currentColor"/>
                                        </svg>
                                    </span>深色
                                    <span class="check" aria-hidden="true">✓</span>
                                </button>
                            </li>
                        </ul>
                    </div>
                    <button type="button" class="btn btn-outline-secondary btn-sm" id="btn-token-check">
                        检测 Token
                    </button>
                    <button type="button" class="btn btn-primary btn-refresh" id="btn-refresh">
                        <span class="spinner-border spinner-border-sm d-none" id="refresh-spinner" aria-hidden="true"></span>
                        <span id="refresh-label">全部刷新</span>
                    </button>
                    <?php if ($authEnabled): ?>
                        <a class="btn btn-outline-secondary btn-sm" href="logout.php">退出</a>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </header>

    <main class="container-xxl py-4">

        <div id="alert-area" class="alert-area"></div>

        <?php if (!$hasToken): ?>
            <div class="alert alert-warning d-flex gap-3 align-items-start" role="alert">
                <div class="fs-4 lh-1">⚠️</div>
                <div>
                    <div class="fw-semibold">尚未配置 GitHub Token</div>
                    <div class="small">
                        请编辑服务器上的 <code>config.local.php</code>，填写 <code>github_token</code>。
                        该文件位于 Web 根目录之外，不会被浏览器访问到。
                        Fine-grained PAT 需要 <strong>User permissions → Starring: Read-only</strong>
                        与 <strong>Repository permissions → Contents: Read-only</strong>。
                    </div>
                </div>
            </div>
        <?php endif; ?>

        <section class="row g-3 stat-row" aria-label="统计">
            <div class="col-6 col-lg-3">
                <div class="stat-card">
                    <div class="stat-label">Star 仓库</div>
                    <div class="stat-value" id="stat-total-stars">–</div>
                    <div class="stat-hint" id="stat-total-hint">共监控的仓库数</div>
                </div>
            </div>
            <div class="col-6 col-lg-3">
                <div class="stat-card">
                    <div class="stat-label">有正式 Release</div>
                    <div class="stat-value text-accent" id="stat-with-release">–</div>
                    <div class="stat-hint" id="stat-latest-hint">最新发布时间 –</div>
                </div>
            </div>
            <div class="col-6 col-lg-3">
                <div class="stat-card">
                    <div class="stat-label">无正式 Release</div>
                    <div class="stat-value" id="stat-without-release">–</div>
                    <div class="stat-hint">仍在后台跟踪检查</div>
                </div>
            </div>
            <div class="col-6 col-lg-3">
                <div class="stat-card">
                    <div class="stat-label">上次全部刷新</div>
                    <div class="stat-value stat-value-sm" id="stat-last-refresh">尚未刷新</div>
                    <div class="stat-hint" id="stat-last-refresh-hint">检查状态 –</div>
                </div>
            </div>
        </section>

        <section class="card progress-panel d-none" id="progress-panel" aria-live="polite">
            <div class="card-body">
                <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-2">
                    <div class="fw-semibold" id="progress-title">正在同步…</div>
                    <div class="small text-muted" id="progress-percent">0%</div>
                </div>
                <div class="progress" role="progressbar" aria-label="同步进度" aria-valuemin="0" aria-valuemax="100"
                     aria-valuenow="0" id="progress-bar-wrap">
                    <div class="progress-bar progress-bar-striped progress-bar-animated" id="progress-bar"
                         style="width: 0%"></div>
                </div>
                <div class="progress-metrics" id="progress-metrics"></div>
            </div>
        </section>

        <section class="toolbar">
            <div class="input-group search-group">
                <span class="input-group-text" aria-hidden="true">
                    <svg width="16" height="16" viewBox="0 0 16 16" fill="currentColor"><path
                                d="M11.742 10.344a6.5 6.5 0 1 0-1.397 1.398h-.001c.03.04.062.078.098.115l3.85 3.85a1 1 0 0 0 1.415-1.414l-3.85-3.85a1.007 1.007 0 0 0-.115-.1zM12 6.5a5.5 5.5 0 1 1-11 0 5.5 5.5 0 0 1 11 0z"/></svg>
                </span>
                <input type="search" class="form-control" id="search" placeholder="搜索仓库名 / 版本号 / 标题"
                       autocomplete="off" spellcheck="false">
            </div>
            <div class="btn-group filter-group" role="group" aria-label="时间筛选">
                <input type="radio" class="btn-check" name="filter" id="filter-7" value="7" autocomplete="off">
                <label class="btn btn-outline-secondary" for="filter-7">最近 7 天</label>
                <input type="radio" class="btn-check" name="filter" id="filter-30" value="30" autocomplete="off">
                <label class="btn btn-outline-secondary" for="filter-30">最近 30 天</label>
                <input type="radio" class="btn-check" name="filter" id="filter-all" value="all" autocomplete="off" checked>
                <label class="btn btn-outline-secondary" for="filter-all">全部时间</label>
            </div>
            <div class="ms-auto small text-muted" id="list-count"></div>
        </section>

        <section id="release-list" class="release-list" aria-live="polite"></section>

        <div id="empty-state" class="empty-state d-none">
            <div class="empty-icon">☆</div>
            <div class="empty-title" id="empty-title">暂无数据</div>
            <div class="empty-text" id="empty-text">点击右上角「全部刷新」，开始同步你的 Star 仓库。</div>
        </div>

        <div class="list-footer small text-muted">
            排序依据：Release 发布时间（<code>published_at</code>）倒序 · 时区 <?= Support::h($timezone) ?>
            · 数据仅保存在服务端 JSON 文件
        </div>
    </main>

    <footer class="app-footer">
        <div class="container-xxl d-flex flex-wrap justify-content-between gap-2">
            <span>GitHub Star Release Monitor · PHP + JSON 文件存储，无数据库、无定时任务</span>
            <span id="footer-rate" class="text-muted"></span>
        </div>
    </footer>
</div>

<div class="toast-container position-fixed bottom-0 end-0 p-3" id="toast-container"></div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"
        integrity="sha384-YvpcrYf0tY3lHB60NNkmXc5s9fDVZLESaAA55NDzOxhy9GkcIdslK1eN7N6jIeHz"
        crossorigin="anonymous"></script>
<script src="assets/js/app.js"></script>
</body>
</html>
