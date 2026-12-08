<?php
declare(strict_types=1);

namespace App;

/**
 * 轻量服务容器（按需构建单例）。不使用任何框架或依赖注入容器。
 */
final class App
{
    private static ?self $instance = null;

    public Config $config;
    public Logger $log;
    public JsonStorage $storage;
    public GitHubClient $client;
    public ReleaseChecker $checker;
    public RepositoryManager $repos;
    public RefreshManager $refresh;

    private function __construct(Config $config, ?\Closure $transport = null)
    {
        $this->config = $config;
        $this->log = new Logger($config->logDir());
        $this->storage = new JsonStorage($config->storageDir());
        $this->client = new GitHubClient($config, $transport);
        $this->checker = new ReleaseChecker($this->client);
        $this->repos = new RepositoryManager($this->storage, $this->client, $this->checker, $this->log);
        $this->refresh = new RefreshManager($config, $this->storage, $this->repos, $this->client, $this->log);
    }

    public static function build(Config $config, ?\Closure $transport = null): self
    {
        return new self($config, $transport);
    }

    public static function get(): self
    {
        if (self::$instance === null) {
            self::$instance = new self(Config::load());
        }
        return self::$instance;
    }

    public static function setInstance(?self $instance): void
    {
        self::$instance = $instance;
    }
}
