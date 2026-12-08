# GitHub Star Release Monitor

一个轻量级的 GitHub Release 监控工具：自动获取当前账号 **Star 的全部仓库**，抓取每个仓库**最新的正式 Release**（`/releases/latest`，不含 Draft / Prerelease），混合排列在一个网页中，按 Release 发布时间倒序展示。

- 全部数据保存为服务器上的 JSON 文件，**无数据库、无 Redis、无 Composer、无 Node、无 Cron、无常驻进程**。
- GitHub Token 与所有 API 请求都只在 **PHP 后端**处理，浏览器永远拿不到 Token，也不会直接请求 `api.github.com`。
- 需要时点击「全部刷新」即可同步，也支持对单个仓库单独检查。

---

## 目录

1. [功能特性](#功能特性)
2. [运行环境](#运行环境)
3. [目录结构](#目录结构)
4. [快速开始（本地）](#快速开始本地)
5. [配置说明](#配置说明)
6. [GitHub PAT 权限](#github-pat-权限)
7. [Token 连通性检测](#token-连通性检测)
8. [部署：Nginx + PHP-FPM](#部署nginx--php-fpm)
9. [首次运行与初始化](#首次运行与初始化)
10. [检查规则](#检查规则)
11. [数据文件结构](#数据文件结构)
12. [HTTP 接口](#http-接口)
13. [前端功能](#前端功能)
14. [安全设计](#安全设计)
15. [测试](#测试)
16. [常见问题](#常见问题)

---

## 功能特性

| 能力 | 说明 |
|---|---|
| Star 自动发现 | 每次全部刷新都重新拉取完整 Star 列表（自动分页），新增 Star 立即检查，取消 Star 自动移除 |
| 只跟踪正式 Release | 使用 `GET /repos/{owner}/{repo}/releases/latest`，天然排除 Draft 与 Prerelease，也不追踪 Git Tag |
| 只存最新一条 | 每个仓库只保留最新正式 Release，不保存历史 |
| 混合排序 | 所有仓库的 Release 按 `published_at` 倒序混排，最新发布永远在最上方 |
| 独立检查时间 | 每个仓库单独记录 `last_checked_at` / `last_attempt_at` / `check_status` / `last_error` |
| 分层检查 | 半年内发布过的仓库每次必查；超过半年的按 24 小时节流；从未发过 Release 的也按 24 小时节流 |
| ETag 条件请求 | 每个仓库单独保存 ETag，命中 304 时不下载数据、不消耗主速率额度，仅更新检查时间 |
| 分批刷新 | 浏览器逐批驱动（每批约 10 个仓库），显示进度条；关闭页面后已完成批次的数据不丢失，下次打开可继续任务 |
| 单项目检查 | 每条 Release 后可立即检查对应仓库，不受 24 小时/半年规则限制，且不修改全局刷新时间 |
| 失败保护 | 任何失败（网络、401、403、429、5xx）都不会删除已有 Release 数据 |
| 限流处理 | 读取 `X-RateLimit-*` / `Retry-After`，区分主限流与次要限流，指数退避 + 有界重试 |
| 安全 | Token 不进前端/日志；CSRF 校验；`flock` 文件锁 + 临时文件原子替换；JSON 损坏时备份不覆盖 |
| 深浅色主题 | 默认跟随系统，可手动切换浅色/深色并记住偏好；无闪白，Bootstrap 组件同步适配 |

---

## 运行环境

- **PHP 8.4**（使用 `8.1+` 亦可运行；开发与测试基于 PHP 8.5）
- 必需扩展：`curl`、`json`（PHP 8 内置）
- 可选扩展：`mbstring`（缺失时自动使用 PCRE 兜底，不影响功能）
- Web 服务：**Nginx + PHP-FPM**（Apache 亦可，需自行加 rewrite）
- 磁盘：纯 JSON 文件，数百个仓库仅数百 KB
- 网络：服务器需要能访问 `https://api.github.com`

> 不需要 MySQL / MariaDB / Redis / SQLite / Composer / Node.js / 任何 PHP 框架 / Cron / 常驻进程。

---

## 目录结构

```text
github-monitor/
├── config.example.php          # 配置示例（可提交）
├── config.local.php            # 你的真实配置（含 Token，已在 .gitignore 中）
├── app/                        # 后端类库（位于 Web 根目录之外）
│   ├── bootstrap.php           # 引导：常量、加载类、输出缓冲、错误处理
│   ├── App.php                 # 极简服务容器
│   ├── Config.php              # 配置加载与校验
│   ├── Support.php             # 日历月、ISO 时间、分页 Link、截断、脱敏
│   ├── Logger.php              # logs/sync.log 写入（自动脱敏 + 轮转）
│   ├── Exceptions.php          # AppException / GitHubException / StorageException
│   ├── JsonStorage.php         # flock 事务 + 临时文件原子替换 + 损坏备份
│   ├── GitHubClient.php        # cURL 客户端：分页、ETag、限流、重试、Token 检测
│   ├── ReleaseChecker.php      # 单仓库检查与结果归类（200/304/404/401/403/5xx）
│   ├── RepositoryManager.php   # repos.json 读写、Star 对齐、统计、列表输出
│   ├── RefreshManager.php      # 分层规则、分批任务、暂停/恢复、全局刷新时间
│   ├── Security.php            # 会话、CSRF、可选密码保护
│   └── Api.php                 # JSON 响应封装与统一异常处理
├── public/                     # 唯一的 Web 根目录
│   ├── index.php
│   ├── login.php / logout.php  # 仅当开启 PHP 密码保护时使用
│   ├── ping.php                # 健康检查（?full=1 输出详情）
│   ├── api/
│   │   ├── _common.php
│   │   ├── status.php
│   │   ├── releases.php
│   │   ├── refresh-start.php
│   │   ├── refresh-batch.php
│   │   ├── check-repository.php
│   │   └── test-token.php
│   └── assets/
│       ├── css/style.css
│       └── js/app.js
├── storage/                    # JSON 数据（Web 根目录之外）
│   ├── repos.json
│   ├── sync.json
│   └── backup/                 # 损坏文件的备份
├── logs/
│   └── sync.log
├── deploy/
│   ├── nginx.conf.example
│   └── php-fpm-pool.example.conf
├── tests/
│   ├── run-tests.php           # 模拟测试（33 项）
│   ├── FakeGitHub.php          # 假 GitHub transport
│   ├── fake-github-server.php  # 本地联调用的假 GitHub 服务
│   └── fake-state.json
└── README.md
```

---

## 快速开始（本地）

```bash
# 1. 复制配置并填入 Token
cp config.example.php config.local.php
#    编辑 config.local.php：设置 github_token

# 2. 确认 PHP 已启用 curl
php -m | grep curl

# 3. 启动内置服务器（仅用于本地开发，不要用于生产）
php -S 127.0.0.1:8000 -t public

# 4. 打开 http://127.0.0.1:8000/index.php
```

首次访问时 `storage/repos.json`、`sync.json` 会自动创建，无需手工初始化。

> Windows 本地如果没有 `php.ini`，可以这样带上 curl 扩展：
> `php -d extension_dir="D:\path\to\php\ext" -d extension=curl -S 127.0.0.1:8000 -t public`

---

## 配置说明

`config.local.php` 返回一个 PHP 数组（推荐 `require config.example.php` 后覆盖少量字段）。

| 配置项 | 默认值 | 说明 |
|---|---|---|
| `github_token` | 空 | **必填**。Fine-grained PAT 或经典 PAT，仅服务端使用 |
| `github_api_version` | `2026-03-10` | 请求头 `X-GitHub-Api-Version` |
| `github_api_base` | `https://api.github.com` | GitHub Enterprise 可改；普通用户不要动 |
| `timezone` | `Asia/Taipei` | 页面展示时区；GitHub 时间统一按 UTC 存储 |
| `batch_size` | `10` | 每批检查的仓库数（1~50） |
| `stale_months` | `6` | 「最近半年」的日历月数 |
| `old_repo_check_interval` | `86400` | 超过半年的仓库 / 确认无 Release 的仓库，两次成功检查的最小间隔（秒） |
| `timeout` / `connect_timeout` | `20` / `10` | cURL 超时（秒） |
| `max_retries` | `2` | 网络错误与 5xx 的最大重试次数（0 表示不重试） |
| `storage_dir` / `log_dir` | `__DIR__/storage`、`__DIR__/logs` | 必须在 Web 根目录之外，且 PHP 进程可写 |
| `auth.enabled` | `false` | 是否启用 PHP 会话密码保护 |
| `auth.username` / `auth.password_hash` | `admin` / 空 | 密码哈希用 `password_hash()` 生成 |
| `allow_insecure_api` | `false` | 仅本地联调时允许 `http://` 访问 API（回环地址默认已允许） |

生成密码哈希：

```bash
php -r "echo password_hash('你的密码', PASSWORD_DEFAULT), PHP_EOL;"
```

> 配置文件请保存为 **UTF-8 无 BOM**。程序已用输出缓冲兜底，但 BOM 会污染页面输出。

---

## GitHub PAT 权限

推荐 **Fine-grained personal access token**：

| 权限类别 | 权限 | 级别 |
|---|---|---|
| User permissions | **Starring** | Read-only |
| Repository permissions | **Contents** | Read-only |

说明：

- `Starring: Read-only` 用于 `GET /user/starred` 拉取全部 Star 仓库。
- `Contents: Read-only` 用于读取 Release（`/releases/latest`）。
- 需要监控**私有仓库**的 Release 时，Token 必须在 *Repository access* 中选中这些仓库，否则会返回 404。
- 经典 PAT（classic）需要 `read:user`（至少 `public_repo`，私有仓库需 `repo`）。
- Token 只写在服务器上的 `config.local.php`，**不要**发给任何人或 AI 工具，也绝不要写进前端代码。

> 已有 Token 只要具备上述实际权限即可直接复用。

---

## Token 连通性检测

页面右上角提供「检测 Token」按钮，调用 `POST /api/test-token.php`，返回：

| 状态 | 含义 |
|---|---|
| `ok` | Token 有效，能够读取 Star 列表，同时返回剩余速率额度 |
| `invalid_token` | HTTP 401：Token 无效或已过期 |
| `insufficient_scope` | HTTP 403/404 且非限流：缺少 `Starring: Read-only` 权限 |
| `rate_limited` | 请求被限流，返回建议等待秒数 |
| `network_error` | 服务器无法访问 `api.github.com` |
| `no_token` | 尚未配置 Token |

---

## 部署：Nginx + PHP-FPM

### 1. 放置代码

```bash
sudo mkdir -p /var/www/github-monitor
sudo rsync -a --exclude '.git' --exclude 'storage/*.json' ./ /var/www/github-monitor/
cd /var/www/github-monitor
cp config.example.php config.local.php
```

### 2. 目录权限

```bash
sudo chown -R www-data:www-data storage logs
sudo chmod 775 storage logs
sudo chmod 640 config.local.php
sudo find public -type d -exec chmod 755 {} \;
sudo find public -type f -exec chmod 644 {} \;
```

`config.local.php`、`storage/`、`logs/`、`app/` 都**不在** `public/` 之内，因此天然无法通过 HTTP 访问；`storage/.htaccess` 与 `logs/.htaccess` 为 Apache 场景提供兜底。

### 3. 安装 PHP 扩展

```bash
sudo apt install php8.4-fpm php8.4-curl
sudo systemctl restart php8.4-fpm
php -m | grep -E 'curl|json'
```

### 4. Nginx

```bash
sudo cp deploy/nginx.conf.example /etc/nginx/sites-available/github-monitor
sudo ln -s /etc/nginx/sites-available/github-monitor /etc/nginx/sites-enabled/
# 修改 server_name、证书路径、fastcgi_pass 的 PHP 版本
sudo nginx -t && sudo systemctl reload nginx
```

关键点：`root` 必须指向 `public/`；`fastcgi_read_timeout` 建议 ≥ 120s。

### 5. 访问保护（二选一或同时使用）

- **Nginx Basic Auth（推荐）**
  ```bash
  sudo htpasswd -c /etc/nginx/.htpasswd admin
  ```
  配置示例中已包含 `auth_basic` 指令。
- **PHP 会话密码保护**：在 `config.local.php` 中设置
  ```php
  'auth' => [
      'enabled' => true,
      'username' => 'admin',
      'password_hash' => '$2y$10$....',   // password_hash() 生成
  ],
  ```

### 6. 验证

```bash
curl -s https://monitor.example.com/ping.php            # 期望输出 pong
curl -s https://monitor.example.com/ping.php?full=1
```

`?full=1` 会返回 PHP 版本、curl 是否可用、storage/logs 是否可写、Token 是否已配置、数据文件大小（不含任何密钥）。

---

## 首次运行与初始化

1. 浏览器打开站点，输入 Basic Auth（如已启用）。
2. 点击右上角「检测 Token」，确认状态为 `Token 有效`。
3. 点击「全部刷新」：
   - 后端拉取完整 Star 列表并写入 `repos.json`；
   - 按分层规则生成待检查队列；
   - 浏览器逐批调用 `refresh-batch.php`，页面显示进度条与计数；
   - 全部完成后写入 `last_full_refresh_at`，列表自动刷新。
4. 首次同步会为每个仓库请求一次 Release（新 Star 的仓库必须检查），请求量约为「Star 数」；之后大部分仓库会走 ETag 304，开销很低。

数据文件缺失时会自动创建，无需手工初始化。

---

## 检查规则

每次「全部刷新」都会重新拉取 Star 列表，然后按下表决定哪些仓库需要请求 GitHub：

| 仓库状态 | 判定依据 | 本次是否检查 |
|---|---|---|
| 新增 Star / 从未检查过 | `last_checked_at = null` | ✅ 立即检查 |
| 最新 Release 的 `published_at` 在最近 N 个日历月内 | 例：N=6 | ✅ **每次必查**（忽略上次检查时间） |
| 最新 Release 超过 N 个月，且距上次成功检查 ≥ 24h | `last_checked_at` | ✅ 检查 |
| 最新 Release 超过 N 个月，且距上次成功检查 < 24h | — | ⏭ 跳过 |
| 从未发布正式 Release，第一次发现 | — | ✅ 立即检查 |
| 从未发布正式 Release，已成功确认过且 < 24h | — | ⏭ 跳过 |
| 从未发布正式 Release，已成功确认过且 ≥ 24h | — | ✅ 重新检查 |

「半年」使用**日历月**计算（`2026-03-31` 回退 6 个月为 `2025-09-30`，月末自动收敛），不是 180 天。

### 什么情况算「成功检查」

| HTTP | 处理 |
|---|---|
| 200 | 更新 Release 数据与 ETag，更新 `last_checked_at` |
| 304 | 不下载数据，仅更新 `last_checked_at` |
| 404（**公开**仓库） | 确认没有正式 Release，`release = null`，更新 `last_checked_at` |
| 404（**私有**仓库） | 无法区分「没有 Release」与「无权访问」，标记 `forbidden`，**不更新** `last_checked_at`，保留旧数据 |
| 401 | Token 无效，中断本批任务，标记 `error` |
| 403 / 429（限流） | 暂停任务并给出等待时间，标记 `rate_limited` |
| 5xx / 网络错误 | 有界重试后标记 `error`，保留旧数据 |

失败时只更新 `last_attempt_at`、`last_error`、`check_status`，**永不删除**已成功获取的 Release。

### ETag 与速率

- 每个仓库保存独立的 `etag`，下次请求带 `If-None-Match`；
- 命中 304 时 GitHub 不消耗主速率额度（仍受次要限流约束）；
- 读取 `X-RateLimit-Remaining` / `X-RateLimit-Reset` / `Retry-After`；
- 主限流（remaining=0）→ 暂停任务到 reset 时间；
- 次要限流 → 指数退避（1s/2s，最多两次）后暂停；
- 重试次数上限由 `max_retries` 控制，绝不无限重试；
- 一次只处理 `batch_size` 个仓库，不会并发上百个请求。

---

## 数据文件结构

### `storage/repos.json`

```json
{
    "owner/repository": {
        "id": 123456,
        "full_name": "owner/repository",
        "html_url": "https://github.com/owner/repository",
        "private": false,
        "description": "…",

        "release": {
            "id": 123456,
            "tag_name": "v1.2.3",
            "name": "Version 1.2.3",
            "body": "Release notes",
            "published_at": "2026-12-08T10:00:00Z",
            "created_at": "2026-12-08T09:00:00Z",
            "html_url": "https://github.com/owner/repository/releases/tag/v1.2.3",
            "draft": false,
            "prerelease": false
        },

        "etag": "\"abc123\"",
        "last_checked_at": "2026-12-08T14:30:00Z",
        "last_attempt_at": "2026-12-08T14:30:00Z",
        "check_status": "success",
        "last_error": null,
        "last_http_status": 200,
        "discovered_at": "2026-11-01T00:00:00Z"
    }
}
```

- 当前 Star 的所有仓库都有记录；取消 Star 的会被删除。
- 没有正式 Release 的仓库 `release = null`，但检查记录继续保留。
- `check_status` 取值：`pending` / `success` / `no_release` / `forbidden` / `rate_limited` / `error`。

### `storage/sync.json`

```json
{
    "last_full_refresh_at": "2026-12-08T14:30:25Z",
    "last_full_refresh_status": "success",
    "total_stars": 386,
    "total_releases": 218,
    "checked": 100,
    "skipped": 250,
    "failed": 5,
    "new_releases": 3,
    "refresh_started_at": null,
    "refresh_job": null,
    "rate": { "remaining": 4832, "limit": 5000, "reset": 1767225600, "updated_at": "…" }
}
```

刷新进行中时 `refresh_job` 保存任务状态（`id`、剩余队列、计数、暂停信息），浏览器关闭后再打开页面可以继续未完成的任务；超过 15 分钟无进展的任务会被判定为已中断，允许重新开始。

### 并发与原子性

- 所有「读-改-写」都在 `flock()` 排他锁内完成（`storage/.app.lock`）；
- 刷新任务本身另有 `storage/refresh.lock` 互斥，避免重复启动；
- 写入先写临时文件，`fflush` + `fsync` 后 `rename()` 原子替换；
- 网络请求**永远不在持锁期间**执行，避免长时间锁表。

---

## HTTP 接口

| 方法 | 路径 | 说明 |
|---|---|---|
| GET | `/api/status.php` | 统计信息、上次刷新状态、当前任务、限流信息、公开配置 |
| GET | `/api/releases.php` | 全部有 Release 的仓库，按 `published_at` 倒序 |
| POST | `/api/refresh-start.php` | 拉取 Star 列表 → 规划 → 建立任务（已有任务时返回 `busy`） |
| POST | `/api/refresh-batch.php` | 处理一批（默认 10 个），返回进度；`job_id` 必填 |
| POST | `/api/check-repository.php` | 单仓库检查，`repo=owner/name` 必须在当前 Star 列表中 |
| POST | `/api/test-token.php` | Token 连通性检测 |

统一响应格式：

```json
{ "ok": true,  "data": { } }
{ "ok": false, "error": "错误说明", "code": "csrf|invalid_input|rate_limited|…" }
```

所有 POST 接口都要求请求头 `X-CSRF-Token`（来自页面 `<meta name="csrf-token">`），不匹配返回 403。

`status.php` 返回的 `job` 结构（供进度条使用）：

```json
{ "id": "…", "total": 120, "processed": 40, "remaining": 80,
  "checked": 36, "skipped": 4, "failed": 0, "new_releases": 2,
  "paused": false, "pause_reason": null, "pause_until": null }
```

---

## 前端功能

- **主题**：默认**跟随系统**深浅色（`prefers-color-scheme` 实时响应），也可在右上角手动切换「跟随系统 / 浅色 / 深色」，偏好存于浏览器 `localStorage`；首屏内联脚本先定主题，避免闪白；`data-bs-theme` 同步切换，Bootstrap 组件（表单、下拉、Toast）一并适配，登录页也继承同一偏好。
- **统计区**：Star 仓库总数、有正式 Release 的数量、无 Release 的数量、上次全部刷新时间与结果、最新 Release 时间、API 剩余额度。
- **全部刷新**：按钮内联 loading，进度面板显示进度条 + 已处理/已检查/已跳过/失败/新 Release；限流会提示并自动等待后继续；Token 失效会明确提示中断原因。
- **任务恢复**：检测到未完成任务时显示「继续任务」。
- **列表**：仓库名（新窗口打开）、版本徽标、Release 标题、发布时间、上次检查时间、检查状态点、错误提示。
- **每行两个按钮**：`检查此项目`（AJAX 局部更新并重新排序）、`打开 Release`（`target="_blank" rel="noopener noreferrer"`），另外提供 `展开说明`。
- **筛选**：仓库名/版本/标题搜索，最近 7 天 / 最近 30 天 / 全部时间。
- **相对时间**：显示为「3 小时前」，悬停可看精确时间，每分钟自动刷新。
- **XSS 防护**：所有文本通过 `textContent` 写入，Release body 以纯文本展示在 `<pre>` 中，不渲染 HTML/Markdown。

前端通过 jsDelivr 加载 Bootstrap 5.3.3（含 SRI 校验）。如果浏览器无法访问外网，可把 Bootstrap 的 CSS/JS 下载到 `public/assets/` 并修改 `index.php` 中的两处引用。

---

## 安全设计

1. Token 只存在于 `config.local.php` 与 PHP 进程内存；不出现在 HTML、JS、AJAX 响应与日志中（日志写入前对敏感字段脱敏）。
2. `config.local.php`、`storage/`、`logs/`、`app/` 全部位于 Web 根目录（`public/`）之外。
3. 浏览器只调用同源的 PHP 接口，任何 GitHub 请求都由后端发起。
4. 页面输出使用 `htmlspecialchars`，前端使用 `textContent`，杜绝 XSS。
5. 所有 POST 接口校验 CSRF Token（`hash_equals`）。
6. 文件写入使用 `flock` 排他锁 + 临时文件 `rename()` 原子替换，避免并发覆盖与半截文件。
7. JSON 损坏时：先备份到 `storage/backup/<name>.corrupt.<时间>.json`；`repos.json` 直接报错并保留原文件（不会覆盖），`sync.json` 备份后重置为初始状态（页面仍可用）。
8. 单个仓库失败不影响其他仓库；刷新失败不清空已有数据。
9. 统一处理 401 / 403 / 404 / 429 / 5xx 与网络异常。
10. 接口只接受 `owner/name` 格式且必须存在于 `repos.json`，无法被用来请求任意 URL。
11. 可选访问保护：Nginx Basic Auth 或 PHP 会话认证（`auth.enabled`）。
12. 仅允许 HTTPS 出站（本地回环地址与显式 `allow_insecure_api` 例外），避免 Token 明文传输。

---

## 测试

```bash
php tests/run-tests.php
```

测试完全离线（注入假 GitHub transport），不需要 curl 扩展、不需要数据库、不访问真实 GitHub。

覆盖场景（35 项）：

- 日历月计算与月末收敛（六个月窗口）
- 新增 Star 自动建档、取消 Star 自动删除、Star 列表分页
- 半年内 Release 强制检查、超过半年 24 小时节流、从未检查立即检查
- 无 Release 仓库的首次检查与 24 小时跳过
- HTTP 200 更新 ETag / 304 命中缓存 / 发布新版本 / 公开仓库 404 / 私有仓库 404
- 500 与网络错误保留旧数据、401 中断、403 限流暂停
- 分批刷新全流程、计数、全局刷新时间、任务中断恢复、超时任务接管
- 批处理遇限流暂停并按等待时间恢复、批处理遇 401 立即停止
- 单项目检查不修改全局刷新时间、拒绝非法仓库名
- 列表只输出有 Release 的仓库并倒序、body 截断
- JSON 损坏备份与不覆盖、原子写入、刷新锁互斥、嵌套事务拒绝
- CSRF 校验、Token 检测四种状态、日志不写 Token 明文

### 本地联调（不访问真实 GitHub）

```bash
# 终端 1：假 GitHub
php -S 127.0.0.1:8898 tests/fake-github-server.php
# 终端 2：应用（config.local.php 中 github_api_base 指向 http://127.0.0.1:8898）
php -S 127.0.0.1:8000 -t public
```

`tests/fake-state.json` 控制假数据（仓库列表、每个仓库的 Release / 404 / ETag），改完即可在页面上看到「发现新 Release」等效果。

---

## 常见问题

**Q：点「全部刷新」提示「尚未配置 GitHub Token」？**
A：编辑 `config.local.php` 的 `github_token`，保存后直接重试（无需重启 PHP-FPM，除非 OPcache 关闭了时间戳校验）。

**Q：提示 Token 权限不足？**
A：Fine-grained PAT 需要 `User permissions → Starring: Read-only` 和 `Repository permissions → Contents: Read-only`；私有仓库还需在 Repository access 中勾选对应仓库。

**Q：某个私有仓库一直显示「权限受限」？**
A：私有仓库的 404 无法区分「没有 Release」与「无权访问」。请确认 Token 对该仓库有 Contents 读取权限；系统会保留该仓库历史 Release 数据，不会清空。

**Q：命中 GitHub 限流怎么办？**
A：页面会显示等待秒数并自动继续；未认证额度为 60 次/小时，认证后 5000 次/小时。项目已用 ETag + 分层检查把请求量压到最低。

**Q：为什么「最近半年」之外的项目不是每次都检查？**
A：为了减少 API 消耗。超过 `stale_months` 的仓库按 `old_repo_check_interval`（默认 24h）节流；这也正是「分层检查」的意义。想更实时可以调小该间隔，或直接使用单项目检查按钮。

**Q：`repos.json` 损坏了怎么办？**
A：系统会把损坏文件备份到 `storage/backup/`，并停止写入以免覆盖。你可以手动修复 JSON，或删除 `repos.json` 后点「全部刷新」重建（会重新抓取所有 Release；Star 列表每次都从 GitHub 获取，不会丢）。

**Q：页面样式全丢了？**
A：Bootstrap 通过 CDN 加载，请确认浏览器能访问 `cdn.jsdelivr.net`；内网环境请改为本地引用（见「前端功能」）。

**Q：能放到子目录（如 `/monitor/`）吗？**
A：可以，前端使用相对路径（`api/...`、`assets/...`），只要 Nginx 的 `root` 仍指向该目录下的 `public/` 即可。

**Q：需要定时任务吗？**
A：不需要。所有同步都由你手动点击触发，刷新状态与队列保存在 `sync.json`，随时可中断/恢复。

---

## 维护

- 日志：`logs/sync.log`，单文件超过 2MB 自动轮转为 `sync.log.1`。
- 备份：定期备份 `storage/repos.json` 即可（`sync.json` 可再生）。
- 升级：替换 `app/`、`public/` 文件即可，数据文件结构向后兼容。
- 卸载：删除项目目录与 Nginx 配置，无数据库残留。
