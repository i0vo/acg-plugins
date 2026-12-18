<?php
declare(strict_types=1);

namespace App\Plugin\Redis;

use App\Util\Plugin;
use Kernel\Component\Singleton;

class Redis
{
    use Singleton;

    private ?\Redis $redis = null;
    private bool $failed = false;
    private array $logged = [];

    public function getRedis(): ?\Redis
    {
        if ($this->failed) {
            return null;
        }
        if ($this->redis !== null) {
            return $this->redis;
        }

        $redis = null;
        $stage = 'config';
        try {
            $config = Plugin::getConfig('Redis');
            if (!is_array($config)) {
                $this->disable($stage);
                return null;
            }
            $host = trim((string)($config['host'] ?? ''));
            $port = (int)($config['port'] ?? 6379);
            $password = (string)($config['auth'] ?? '');
            if ($host === '' || $port < 1 || $port > 65535) {
                $this->disable($stage);
                return null;
            }
            $stage = 'extension';
            if (!class_exists(\Redis::class)) {
                $this->disable($stage);
                return null;
            }
            $stage = 'connect';
            $redis = new \Redis();
            if (!@$redis->connect($host, $port, 3.0)) {
                $this->disable($stage, $redis);
                return null;
            }
            $stage = 'options';
            if (!@$redis->setOption(\Redis::OPT_READ_TIMEOUT, 3.0)) {
                $this->disable($stage, $redis);
                return null;
            }
            $stage = 'auth';
            if ($password !== '' && !@$redis->auth($password)) {
                $this->disable($stage, $redis);
                return null;
            }
            $stage = 'ping';
            if (@$redis->ping() === false) {
                $this->disable($stage, $redis);
                return null;
            }
            $stage = 'options';
            // 仅存取 JSON，避免 PHP 对象反序列化。
            if (!@$redis->setOption(\Redis::OPT_SERIALIZER, \Redis::SERIALIZER_NONE)) {
                $this->disable($stage, $redis);
                return null;
            }
            $this->redis = $redis;
            return $redis;
        } catch (\Throwable $e) {
            $this->disable($stage, $redis);
            return null;
        }
    }

    public function disable(string $stage, ?\Redis $connection = null): void
    {
        $this->failed = true;
        $connection = $connection ?? $this->redis;
        $this->redis = null;
        if ($connection !== null) {
            try {
                @$connection->close();
            } catch (\Throwable $ignored) {
            }
        }
        $this->logFailure($stage);
    }

    public function logFailure(string $stage): void
    {
        $messages = [
            'config' => '配置无效',
            'extension' => 'PHP Redis 扩展不可用',
            'connect' => '连接失败',
            'auth' => '认证失败',
            'ping' => '命令验证失败，请检查认证及连接',
            'options' => '连接选项设置失败',
            'read' => '缓存读取失败',
            'write' => '缓存写入失败',
            'cache' => '缓存处理失败',
        ];
        $stage = isset($messages[$stage]) ? $stage : 'cache';
        if (isset($this->logged[$stage])) {
            return;
        }
        $this->logged[$stage] = true;
        try {
            // 固定文案，不记录密码、参数或异常原文。
            $path = dirname(__DIR__, 3) . '/runtime.log';
            if (is_link($path)) {
                return;
            }
            @file_put_contents(
                $path,
                '[' . date('Y-m-d H:i:s') . '] [Redis] '
                . $messages[$stage] . '；当前请求跳过缓存。' . PHP_EOL,
                FILE_APPEND | LOCK_EX
            );
        } catch (\Throwable $ignored) {
        }
    }
}
