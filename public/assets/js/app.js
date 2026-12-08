/* GitHub Star Release Monitor — 前端交互（原生 JS，无构建步骤） */
(() => {
    'use strict';

    const CSRF = (document.querySelector('meta[name="csrf-token"]') || {}).content || '';

    const state = {
        releases: [],
        stats: {},
        refresh: {},
        config: {},
        job: null,
        query: '',
        filter: 'all',
        expanded: new Set(),
        checking: new Set(),
        running: false,
    };

    const dom = {};

    /* ===================== 工具函数 ===================== */

    function $(id) {
        return document.getElementById(id);
    }

    function sleep(ms) {
        return new Promise((resolve) => setTimeout(resolve, ms));
    }

    function parseTime(value) {
        if (!value) return null;
        const ts = Date.parse(value);
        return Number.isFinite(ts) ? ts : null;
    }

    function fmtRelative(value) {
        const ts = parseTime(value);
        if (ts === null) return '—';
        const diff = Math.floor((Date.now() - ts) / 1000);

        if (diff < 0) return '刚刚';
        if (diff < 60) return '刚刚';
        if (diff < 3600) return `${Math.floor(diff / 60)} 分钟前`;
        if (diff < 86400) return `${Math.floor(diff / 3600)} 小时前`;
        if (diff < 86400 * 30) return `${Math.floor(diff / 86400)} 天前`;
        if (diff < 86400 * 365) return `${Math.floor(diff / (86400 * 30))} 个月前`;
        return `${Math.floor(diff / (86400 * 365))} 年前`;
    }

    function fmtAbsolute(value) {
        const ts = parseTime(value);
        if (ts === null) return '—';
        return new Date(ts).toLocaleString('zh-CN', {
            year: 'numeric', month: '2-digit', day: '2-digit',
            hour: '2-digit', minute: '2-digit',
        });
    }

    function el(tag, className, text) {
        const node = document.createElement(tag);
        if (className) node.className = className;
        if (text !== undefined && text !== null) node.textContent = String(text);
        return node;
    }

    function statusMeta(item) {
        if (!item.last_checked_at) {
            return { dot: 'warn', cls: 'warn', label: '尚未成功检查' };
        }
        switch (item.check_status) {
            case 'success':
                return { dot: 'ok', cls: 'ok', label: '检查正常' };
            case 'no_release':
                return { dot: 'ok', cls: 'ok', label: '已确认无 Release' };
            case 'forbidden':
                return { dot: 'warn', cls: 'warn', label: '权限受限' };
            case 'rate_limited':
                return { dot: 'bad', cls: 'bad', label: '被限流' };
            case 'error':
                return { dot: 'bad', cls: 'bad', label: '检查失败' };
            default:
                return { dot: '', cls: '', label: item.check_status || '未知' };
        }
    }

    /* ===================== 主题（跟随系统 / 浅色 / 深色） ===================== */

    const THEME_KEY = 'gsrm-theme';

    // 用内联 SVG 而不是字符符号，避免不同字体下图标缺失
    const THEME_ICONS = {
        auto: '<svg viewBox="0 0 16 16" width="13" height="13" aria-hidden="true">'
            + '<circle cx="8" cy="8" r="6.1" fill="none" stroke="currentColor" stroke-width="1.4"/>'
            + '<path d="M8 1.9a6.1 6.1 0 0 0 0 12.2z" fill="currentColor"/></svg>',
        light: '<svg viewBox="0 0 16 16" width="13" height="13" aria-hidden="true">'
            + '<circle cx="8" cy="8" r="3.1" fill="currentColor"/>'
            + '<g stroke="currentColor" stroke-width="1.3" stroke-linecap="round">'
            + '<path d="M8 1.1v1.9M8 13v1.9M1.1 8h1.9M13 8h1.9M3.1 3.1l1.3 1.3M11.6 11.6l1.3 1.3M12.9 3.1l-1.3 1.3M4.4 11.6l-1.3 1.3"/>'
            + '</g></svg>',
        dark: '<svg viewBox="0 0 16 16" width="13" height="13" aria-hidden="true">'
            + '<path d="M13.6 9.7A6 6 0 1 1 6.3 2.4a4.9 4.9 0 0 0 7.3 7.3z" fill="currentColor"/></svg>',
    };

    const THEME_META = {
        auto: { label: '跟随系统' },
        light: { label: '浅色' },
        dark: { label: '深色' },
    };

    function systemPrefersDark() {
        return window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches;
    }

    function getThemePref() {
        try {
            const saved = localStorage.getItem(THEME_KEY);
            if (saved === 'light' || saved === 'dark' || saved === 'auto') return saved;
        } catch (err) {
            /* 隐私模式下 localStorage 不可用，退回自动 */
        }
        return 'auto';
    }

    function updateThemeUI(pref) {
        const meta = THEME_META[pref] || THEME_META.auto;
        if (dom.themeLabel) dom.themeLabel.textContent = meta.label;
        if (dom.themeIcon) dom.themeIcon.innerHTML = THEME_ICONS[pref] || THEME_ICONS.auto;
        if (dom.themeMenu) {
            dom.themeMenu.querySelectorAll('[data-theme-choice]').forEach((item) => {
                item.classList.toggle('is-current', item.dataset.themeChoice === pref);
            });
        }
    }

    function applyTheme(pref) {
        const resolved = pref === 'auto' ? (systemPrefersDark() ? 'dark' : 'light') : pref;
        const root = document.documentElement;

        root.dataset.theme = resolved;
        root.dataset.themePref = pref;
        root.dataset.bsTheme = resolved;
        root.style.colorScheme = resolved;

        updateThemeUI(pref);
    }

    function setThemePref(pref) {
        try {
            localStorage.setItem(THEME_KEY, pref);
        } catch (err) {
            /* 存不了就只在本次会话生效 */
        }
        applyTheme(pref);
    }

    function initTheme() {
        applyTheme(getThemePref());

        // 系统切换深/浅色时，仅在「跟随系统」模式下实时响应
        if (window.matchMedia) {
            const mq = window.matchMedia('(prefers-color-scheme: dark)');
            const onChange = () => {
                if (getThemePref() === 'auto') applyTheme('auto');
            };
            if (typeof mq.addEventListener === 'function') {
                mq.addEventListener('change', onChange);
            } else if (typeof mq.addListener === 'function') {
                mq.addListener(onChange);
            }
        }

        if (dom.themeMenu) {
            dom.themeMenu.addEventListener('click', (event) => {
                const item = event.target.closest('[data-theme-choice]');
                if (!item) return;
                setThemePref(item.dataset.themeChoice);
            });
        }
    }

    /* ===================== 网络请求 ===================== */

    async function api(path, options = {}) {
        const opts = {
            method: options.method || 'GET',
            credentials: 'same-origin',
            headers: {
                'X-CSRF-Token': CSRF,
                'Accept': 'application/json',
            },
        };

        if (options.body !== undefined) {
            opts.headers['Content-Type'] = 'application/json';
            opts.body = JSON.stringify(options.body);
        }

        let response;
        try {
            response = await fetch(path, opts);
        } catch (err) {
            throw new Error('网络请求失败，请检查服务是否可用');
        }

        let payload = null;
        try {
            payload = await response.json();
        } catch (err) {
            throw new Error(`接口返回异常（HTTP ${response.status}）`);
        }

        if (!payload || payload.ok !== true) {
            const message = (payload && payload.error) ? payload.error : `请求失败（HTTP ${response.status}）`;
            const error = new Error(message);
            error.code = payload ? payload.code : 'unknown';
            error.payload = payload;
            throw error;
        }

        return payload;
    }

    /* ===================== 提示 ===================== */

    function showAlert(message, type = 'info', keep = false) {
        const area = dom.alertArea;
        if (!area) return;

        const box = el('div', `alert alert-${type} alert-dismissible fade show`);
        box.setAttribute('role', 'alert');
        box.appendChild(el('div', 'alert-body', message));

        const close = el('button', 'btn-close');
        close.type = 'button';
        close.setAttribute('data-bs-dismiss', 'alert');
        close.setAttribute('aria-label', '关闭');
        box.appendChild(close);

        area.innerHTML = '';
        area.appendChild(box);

        if (!keep) {
            setTimeout(() => {
                if (box.parentNode) {
                    box.classList.remove('show');
                    setTimeout(() => box.remove(), 200);
                }
            }, 9000);
        }
    }

    function toast(message, type = 'info') {
        const container = dom.toastContainer;
        if (!container) return;

        const wrapper = el('div', 'toast align-items-center border-0');
        wrapper.setAttribute('role', 'status');
        wrapper.classList.add(type === 'danger' ? 'text-bg-danger'
            : type === 'success' ? 'text-bg-success'
                : type === 'warning' ? 'text-bg-warning' : 'text-bg-dark');

        const body = el('div', 'd-flex');
        const text = el('div', 'toast-body', message);
        const close = el('button', 'btn-close btn-close-white me-2 m-auto');
        close.type = 'button';
        close.setAttribute('data-bs-dismiss', 'toast');
        close.setAttribute('aria-label', '关闭');
        body.appendChild(text);
        body.appendChild(close);
        wrapper.appendChild(body);
        container.appendChild(wrapper);

        if (window.bootstrap && window.bootstrap.Toast) {
            const instance = window.bootstrap.Toast.getOrCreateInstance(wrapper, { delay: 5000 });
            wrapper.addEventListener('hidden.bs.toast', () => wrapper.remove());
            instance.show();
        } else {
            setTimeout(() => wrapper.remove(), 5000);
        }
    }

    /* ===================== 统计区 ===================== */

    function renderStats() {
        const stats = state.stats || {};

        dom.statTotal.textContent = stats.total_stars != null ? stats.total_stars : '–';
        dom.statWithRelease.textContent = stats.with_release != null ? stats.with_release : '–';
        dom.statWithoutRelease.textContent = stats.without_release != null ? stats.without_release : '–';

        if (stats.latest_published_at) {
            dom.statLatestHint.textContent = `最新 Release：${fmtRelative(stats.latest_published_at)}`;
            dom.statLatestHint.title = fmtAbsolute(stats.latest_published_at);
        } else {
            dom.statLatestHint.textContent = '最新发布时间 –';
            dom.statLatestHint.title = '';
        }

        const refresh = state.refresh || {};
        dom.statTotalHint.textContent = stats.error_count
            ? `其中 ${stats.error_count} 个仓库检查异常`
            : '共监控的仓库数';

        if (refresh.last_full_refresh_at) {
            dom.statLastRefresh.textContent = fmtRelative(refresh.last_full_refresh_at);
            dom.statLastRefresh.title = fmtAbsolute(refresh.last_full_refresh_at);
        } else {
            dom.statLastRefresh.textContent = '尚未刷新';
            dom.statLastRefresh.title = '';
        }

        const statusMap = {
            success: '成功',
            partial: '部分失败',
            failed: '失败',
            running: '进行中',
            never: '–',
        };
        const statusText = statusMap[refresh.last_full_refresh_status] || refresh.last_full_refresh_status || '–';
        if (refresh.last_full_refresh_at) {
            const bits = [`上次结果 ${statusText}`, `检查 ${refresh.checked || 0}`, `跳过 ${refresh.skipped || 0}`];
            if (refresh.failed) bits.push(`失败 ${refresh.failed}`);
            if (refresh.new_releases) bits.push(`新 Release ${refresh.new_releases}`);
            dom.statLastRefreshHint.textContent = bits.join(' · ');
        } else {
            dom.statLastRefreshHint.textContent = '点击「全部刷新」开始第一次同步';
        }

        if (state.rate && state.rate.remaining != null) {
            dom.footerRate.textContent = `GitHub API 剩余额度 ${state.rate.remaining}`
                + (state.rate.limit != null ? ` / ${state.rate.limit}` : '');
        }
    }

    /* ===================== 列表渲染 ===================== */

    function filterCutoff() {
        if (state.filter === 'all') return null;
        const days = Number(state.filter);
        return Date.now() - days * 86400 * 1000;
    }

    function visibleReleases() {
        const query = state.query.trim().toLowerCase();
        const cutoff = filterCutoff();

        const list = state.releases.filter((item) => {
            if (cutoff !== null) {
                const ts = parseTime(item.published_at);
                if (ts === null || ts < cutoff) return false;
            }
            if (query) {
                const haystack = [item.repo, item.tag_name, item.name].join(' ').toLowerCase();
                if (!haystack.includes(query)) return false;
            }
            return true;
        });

        list.sort((a, b) => (parseTime(b.published_at) || 0) - (parseTime(a.published_at) || 0));
        return list;
    }

    function buildRow(item) {
        const card = el('article', 'release-item');
        card.dataset.repo = item.repo;

        const head = el('div', 'release-head');
        const main = el('div', 'release-main');

        const repoLine = el('div', 'repo-line');
        const link = el('a', 'repo-name', item.repo);
        link.href = item.repo_url || `https://github.com/${item.repo}`;
        link.target = '_blank';
        link.rel = 'noopener noreferrer';
        repoLine.appendChild(link);

        repoLine.appendChild(el('span', 'tag-badge', item.tag_name || '(无版本号)'));
        if (item.private) repoLine.appendChild(el('span', 'badge-private', '私有'));
        main.appendChild(repoLine);

        const title = el('div', 'release-name', item.name || item.tag_name || '（未命名 Release）');
        main.appendChild(title);

        const meta = el('div', 'release-meta');

        const published = el('span', 'meta-item');
        published.appendChild(el('span', 'dot ok'));
        published.appendChild(document.createTextNode(`发布于 ${fmtRelative(item.published_at)}`));
        published.title = `发布时间：${fmtAbsolute(item.published_at)}`;
        meta.appendChild(published);

        const checked = el('span', 'meta-item');
        checked.appendChild(document.createTextNode(`上次检查：${fmtRelative(item.last_checked_at)}`));
        checked.title = item.last_checked_at
            ? `上次成功检查：${fmtAbsolute(item.last_checked_at)}`
            : '尚未成功检查过';
        meta.appendChild(checked);

        const status = statusMeta(item);
        const statusEl = el('span', 'meta-item');
        const dot = el('span', `dot ${status.dot}`.trim());
        statusEl.appendChild(dot);
        statusEl.appendChild(el('span', `status-text ${status.cls}`.trim(), status.label));
        if (item.check_status && item.check_status !== 'success') {
            statusEl.title = item.last_error || status.label;
        }
        meta.appendChild(statusEl);

        main.appendChild(meta);
        head.appendChild(main);

        const actions = el('div', 'release-actions');

        const checkBtn = el('button', 'btn btn-check-repo js-check', '检查此项目');
        checkBtn.type = 'button';
        if (state.checking.has(item.repo)) {
            checkBtn.disabled = true;
            checkBtn.textContent = '检查中…';
        }
        actions.appendChild(checkBtn);

        const openBtn = el('a', 'btn btn-outline-secondary', '打开 Release');
        openBtn.href = item.release_url || item.repo_url;
        openBtn.target = '_blank';
        openBtn.rel = 'noopener noreferrer';
        actions.appendChild(openBtn);

        const hasBody = item.body && item.body.trim() !== '';
        if (hasBody) {
            const expanded = state.expanded.has(item.repo);
            const toggle = el('button', 'btn btn-link js-toggle', expanded ? '收起说明' : '展开说明');
            toggle.type = 'button';
            toggle.setAttribute('aria-expanded', expanded ? 'true' : 'false');
            actions.appendChild(toggle);
        }

        head.appendChild(actions);
        card.appendChild(head);

        if (item.last_error && item.check_status !== 'success') {
            card.appendChild(el('div', 'release-error', item.last_error));
        }

        if (hasBody) {
            const expandedNow = state.expanded.has(item.repo);
            const wrap = el('div', `release-body-wrap collapse${expandedNow ? ' show' : ''}`);
            const pre = el('pre', 'release-body', item.body);
            wrap.appendChild(pre);
            if (item.body_truncated) {
                wrap.appendChild(el('div', 'body-hint', '（Release 说明过长，已截断显示，完整内容请打开 Release 页面）'));
            }
            card.appendChild(wrap);
        }

        return card;
    }

    function renderList() {
        const container = dom.releaseList;
        const list = visibleReleases();

        container.innerHTML = '';
        state.lastVisible = list.length;

        const total = state.releases.length;
        const fragment = document.createDocumentFragment();
        list.forEach((item) => fragment.appendChild(buildRow(item)));
        container.appendChild(fragment);

        dom.listCount.textContent = total === 0
            ? ''
            : `显示 ${list.length} / ${total} 个有 Release 的仓库`;

        if (list.length === 0) {
            dom.emptyState.classList.remove('d-none');
            if (total === 0) {
                if (!state.stats || state.stats.total_stars === 0) {
                    dom.emptyTitle.textContent = '还没有同步数据';
                    dom.emptyText.textContent = '点击右上角「全部刷新」，开始同步你的 Star 仓库。';
                } else {
                    dom.emptyTitle.textContent = '当前 Star 的仓库都还没有正式 Release';
                    dom.emptyText.textContent = '这些仓库仍会被持续跟踪检查，一旦发布正式 Release 就会出现在这里。';
                }
            } else if (state.query.trim() !== '' || state.filter !== 'all') {
                dom.emptyTitle.textContent = '没有匹配的 Release';
                dom.emptyText.textContent = '试试更换关键词，或切换到「全部时间」。';
            } else {
                dom.emptyTitle.textContent = '暂无可显示的 Release';
                dom.emptyText.textContent = '点击「全部刷新」获取最新数据。';
            }
        } else {
            dom.emptyState.classList.add('d-none');
        }
    }

    /* ===================== 进度 ===================== */

    function setRefreshBusy(busy) {
        state.running = busy;
        if (!dom.btnRefresh) return;
        dom.btnRefresh.disabled = busy;
        dom.refreshSpinner.classList.toggle('d-none', !busy);
        dom.refreshLabel.textContent = busy ? '同步中…' : '全部刷新';
    }

    function updateProgress(job) {
        if (!job) return;
        const total = job.total || 0;
        const processed = Math.min(job.processed || 0, total);
        const percent = total > 0 ? Math.round((processed / total) * 100) : 0;

        dom.progressPanel.classList.remove('d-none');
        dom.progressBar.style.width = `${percent}%`;
        dom.progressBarWrap.setAttribute('aria-valuenow', String(percent));
        dom.progressPercent.textContent = `${percent}%`;
        dom.progressTitle.textContent = job.paused ? '同步已暂停' : '正在同步…';

        dom.progressMetrics.innerHTML = '';
        const metrics = [
            ['已处理', `${processed} / ${total}`],
            ['已检查', job.checked || 0],
            ['已跳过', job.skipped || 0],
            ['失败', job.failed || 0],
            ['新 Release', job.new_releases || 0],
        ];
        metrics.forEach(([label, value]) => {
            const span = el('span', '');
            span.appendChild(document.createTextNode(`${label} `));
            span.appendChild(el('strong', '', String(value)));
            dom.progressMetrics.appendChild(span);
        });
    }

    function hideProgress(delay = 0) {
        setTimeout(() => {
            dom.progressPanel.classList.add('d-none');
            dom.progressBar.style.width = '0%';
        }, delay);
    }

    /* ===================== 数据加载 ===================== */

    async function loadStatus() {
        const res = await api('api/status.php');
        const data = res.data;

        state.stats = data.stats || {};
        state.refresh = data.refresh || {};
        state.config = data.config || {};
        state.rate = data.rate || null;
        state.job = data.job || null;

        if (data.storage_warning) {
            showAlert(data.storage_warning, 'warning', true);
        }

        renderStats();
    }

    async function loadReleases() {
        const res = await api('api/releases.php');
        state.releases = res.data.releases || [];
        renderList();
    }

    async function reloadAll() {
        await Promise.all([loadStatus(), loadReleases()]);
        renderStats();
        renderList();
    }

    /* ===================== 全部刷新 ===================== */

    function showJobResumeBanner(job) {
        if (!job) return;
        const area = dom.alertArea;
        const box = el('div', 'alert alert-info d-flex flex-wrap align-items-center gap-3');
        box.setAttribute('role', 'alert');

        const text = el('div', 'flex-grow-1');
        text.appendChild(el('div', 'fw-semibold', '检测到未完成的同步任务'));
        text.appendChild(el('div', 'small',
            `任务开始于 ${fmtAbsolute(job.started_at)}，已处理 ${job.processed} / ${job.total} 个仓库。`));
        box.appendChild(text);

        const resume = el('button', 'btn btn-sm btn-primary', '继续任务');
        resume.type = 'button';
        resume.addEventListener('click', async () => {
            box.remove();
            state.job = job;
            setRefreshBusy(true);
            updateProgress(job);
            await runBatches();
            setRefreshBusy(false);
        });
        box.appendChild(resume);

        area.appendChild(box);
    }

    async function startFullRefresh() {
        if (state.running) return;

        setRefreshBusy(true);
        try {
            const res = await api('api/refresh-start.php', { method: 'POST', body: {} });
            const data = res.data;

            if (data.busy) {
                state.job = data.job;
                if (state.job) {
                    showAlert(data.message || '已有任务在执行，正在继续该任务…', 'warning');
                    updateProgress(state.job);
                    await runBatches();
                } else {
                    showAlert(data.message || '已有刷新任务正在执行，请稍后重试', 'warning');
                }
                return;
            }

            if (data.plan && data.plan.queue === 0) {
                const summary = data.summary || {};
                showAlert(
                    `同步完成：无需检查任何仓库（跳过 ${summary.skipped || (data.plan && data.plan.skipped) || 0} 个）`,
                    'success'
                );
                await reloadAll();
                return;
            }

            const added = (data.reconcile && data.reconcile.added) ? data.reconcile.added.length : 0;
            const removed = (data.reconcile && data.reconcile.removed) ? data.reconcile.removed.length : 0;
            if (added || removed) {
                const bits = [];
                if (added) bits.push(`新增 Star ${added} 个`);
                if (removed) bits.push(`取消 Star ${removed} 个`);
                showAlert(`已更新 Star 列表：${bits.join('，')}。开始检查…`, 'info');
            }

            state.job = data.job;
            updateProgress(state.job);
            await runBatches();
        } catch (err) {
            showAlert(err.message, 'danger');
            hideProgress(1200);
        } finally {
            setRefreshBusy(false);
        }
    }

    async function runBatches() {
        let pauseRetries = 0;

        while (state.job && !state.job.finished) {
            let res;
            try {
                res = await api('api/refresh-batch.php', {
                    method: 'POST',
                    body: { job_id: state.job.id },
                });
            } catch (err) {
                showAlert(`同步中断：${err.message}`, 'danger');
                hideProgress(2000);
                return;
            }

            const data = res.data;

            if (data.job) {
                state.job = data.job;
                updateProgress(data.job);
            }

            if (data.done) {
                state.job = null;
                const summary = data.summary || {};
                const statusWord = summary.last_full_refresh_status === 'success' ? '成功'
                    : summary.last_full_refresh_status === 'partial' ? '部分失败' : '失败';
                showAlert(
                    `全部刷新完成（${statusWord}）：检查 ${summary.checked || 0} · 跳过 ${summary.skipped || 0} · 失败 ${summary.failed || 0} · 新 Release ${summary.new_releases || 0}`,
                    summary.failed ? 'warning' : 'success'
                );
                dom.progressBar.style.width = '100%';
                dom.progressPercent.textContent = '100%';
                await reloadAll();
                hideProgress(1500);
                return;
            }

            if (data.paused) {
                if (data.halt_reason === 'auth_error') {
                    showAlert('GitHub Token 无效或已过期，任务已暂停。请更新 config.local.php 中的 github_token 后点击「继续」。', 'danger', true);
                    return;
                }

                const wait = Math.max(5, Number(data.retry_after) || 30);
                pauseRetries++;
                if (pauseRetries > 8) {
                    showAlert('多次触发 GitHub 限流，已停止自动重试。请稍后重新点击「全部刷新」继续。', 'warning', true);
                    return;
                }

                showAlert(`GitHub API 触发限流，${wait} 秒后自动继续（第 ${pauseRetries} 次）…`, 'warning', true);
                await sleep(wait * 1000);
                continue;
            }

            await sleep(120);
        }
    }

    /* ===================== 单项目检查 ===================== */

    async function checkRepository(repo, button) {
        if (state.checking.has(repo)) return;
        state.checking.add(repo);

        if (button) {
            button.disabled = true;
            button.textContent = '检查中…';
        }

        try {
            const res = await api('api/check-repository.php', {
                method: 'POST',
                body: { repo },
            });
            const data = res.data;

            applyCheckedRepo(repo, data);

            if (data.stats) {
                state.stats = Object.assign({}, state.stats, data.stats);
            }

            const bad = ['error', 'auth_error', 'rate_limited', 'forbidden'].includes(data.outcome);
            toast(data.message || '检查完成', bad ? 'danger' : (data.new_release ? 'success' : 'info'));

            renderStats();
            renderList();
        } catch (err) {
            toast(err.message, 'danger');
        } finally {
            state.checking.delete(repo);
            renderList();
        }
    }

    function applyCheckedRepo(repo, data) {
        const index = state.releases.findIndex((item) => item.repo === repo);

        if (data.release) {
            if (index >= 0) {
                state.releases[index] = data.release;
            } else {
                state.releases.push(data.release);
            }
        } else if (index >= 0) {
            // 已确认没有正式 Release：从列表中移除
            state.releases.splice(index, 1);
        }
    }

    /* ===================== Token 检测 ===================== */

    async function checkToken() {
        const btn = dom.btnTokenCheck;
        btn.disabled = true;
        const original = btn.textContent;
        btn.textContent = '检测中…';

        try {
            const res = await api('api/test-token.php', { method: 'POST', body: {} });
            const data = res.data;
            const rate = data.rate && data.rate.remaining != null
                ? `（API 剩余额度 ${data.rate.remaining}${data.rate.limit != null ? ' / ' + data.rate.limit : ''}）`
                : '';

            showAlert(data.message + rate, data.ok ? 'success' : 'danger', true);

            if (data.rate) {
                state.rate = data.rate;
                renderStats();
            }
        } catch (err) {
            showAlert(`Token 检测失败：${err.message}`, 'danger', true);
        } finally {
            btn.disabled = false;
            btn.textContent = original;
        }
    }

    /* ===================== 事件绑定 ===================== */

    function bindEvents() {
        dom.btnRefresh.addEventListener('click', startFullRefresh);
        dom.btnTokenCheck.addEventListener('click', checkToken);

        dom.search.addEventListener('input', (event) => {
            state.query = event.target.value;
            renderList();
        });

        document.querySelectorAll('input[name="filter"]').forEach((input) => {
            input.addEventListener('change', (event) => {
                if (event.target.checked) {
                    state.filter = event.target.value;
                    renderList();
                }
            });
        });

        dom.releaseList.addEventListener('click', (event) => {
            const item = event.target.closest('.release-item');
            if (!item) return;
            const repo = item.dataset.repo;

            if (event.target.closest('.js-check')) {
                checkRepository(repo, event.target.closest('.js-check'));
                return;
            }

            if (event.target.closest('.js-toggle')) {
                const toggle = event.target.closest('.js-toggle');
                const wrap = item.querySelector('.release-body-wrap');
                if (!wrap) return;

                const isOpen = wrap.classList.toggle('show');
                toggle.textContent = isOpen ? '收起说明' : '展开说明';
                toggle.setAttribute('aria-expanded', isOpen ? 'true' : 'false');

                if (isOpen) {
                    state.expanded.add(repo);
                } else {
                    state.expanded.delete(repo);
                }
            }
        });

        // 每分钟刷新一次“x 分钟前”这类相对时间
        setInterval(() => {
            if (!state.running) {
                renderStats();
                renderList();
            }
        }, 60000);
    }

    /* ===================== 启动 ===================== */

    function collectDom() {
        dom.alertArea = $('alert-area');
        dom.toastContainer = $('toast-container');
        dom.btnRefresh = $('btn-refresh');
        dom.btnTokenCheck = $('btn-token-check');
        dom.themeMenu = $('theme-menu');
        dom.themeLabel = $('theme-label');
        dom.themeIcon = $('theme-icon');
        dom.refreshSpinner = $('refresh-spinner');
        dom.refreshLabel = $('refresh-label');
        dom.statTotal = $('stat-total-stars');
        dom.statWithRelease = $('stat-with-release');
        dom.statWithoutRelease = $('stat-without-release');
        dom.statTotalHint = $('stat-total-hint');
        dom.statLatestHint = $('stat-latest-hint');
        dom.statLastRefresh = $('stat-last-refresh');
        dom.statLastRefreshHint = $('stat-last-refresh-hint');
        dom.progressPanel = $('progress-panel');
        dom.progressBar = $('progress-bar');
        dom.progressBarWrap = $('progress-bar-wrap');
        dom.progressPercent = $('progress-percent');
        dom.progressTitle = $('progress-title');
        dom.progressMetrics = $('progress-metrics');
        dom.releaseList = $('release-list');
        dom.emptyState = $('empty-state');
        dom.emptyTitle = $('empty-title');
        dom.emptyText = $('empty-text');
        dom.listCount = $('list-count');
        dom.footerRate = $('footer-rate');
        dom.search = $('search');
    }

    async function init() {
        collectDom();
        initTheme();
        bindEvents();

        try {
            await reloadAll();
        } catch (err) {
            showAlert(`加载数据失败：${err.message}`, 'danger', true);
            return;
        }

        if (state.job) {
            updateProgress(state.job);
            if (state.job.paused) {
                showAlert('上次同步因限流暂停，可点击下方「继续任务」恢复。', 'warning', true);
                hideProgress(2000);
                showJobResumeBanner(state.job);
            } else {
                showJobResumeBanner(state.job);
            }
        }

        if (state.config && state.config.has_token === false) {
            dom.btnRefresh.title = '请先在 config.local.php 中配置 GitHub Token';
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
